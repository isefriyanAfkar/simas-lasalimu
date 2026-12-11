<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Bacaan untuk layar Daftar UID (hanya membaca, tanpa kunci; UID dipasang
 * lewat KartuPresensiService::daftarkanUid):
 * - rombel yang boleh dipilih: rombel tahun ajaran aktif, lewat RombelSiswa;
 * - daftar siswa aktif anggota sebuah rombel, urut nama lalu NIS, dengan UID
 *   RFID aktif dan tanda kartu QR aktif. Urutan ini satu-satunya, dan
 *   dipakai ulang oleh cetak kartu lewat siswaAktifBerurut();
 * - siswa berikutnya yang belum punya UID, sesudah siswa tertentu menurut
 *   urutan itu. Tidak memutar ke awal daftar: sesudah siswa terakhir
 *   hasilnya null. Siswa yang tidak ada di daftar membuat pencarian mulai
 *   dari awal;
 * - memilih siswa dari stiker QR (kartu QR aktifnya), dengan penolakan
 *   berpesan jelas untuk bacaan yang bukan QR sistem, QR tak dikenal, QR
 *   nonaktif, kartu guru/staf, siswa tidak aktif, dan siswa di luar rombel
 *   yang dipilih.
 */
class PendaftaranUid
{
    public function __construct(
        private RombelSiswa $rombelSiswa,
        private PengenalKartu $pengenalKartu,
        private KeteranganPemegang $keteranganPemegang,
    ) {}

    /**
     * Rombel yang boleh dipilih di layar: id => nama, tahun ajaran aktif.
     *
     * @return array<int, string>
     */
    public function pilihanRombel(): array
    {
        return $this->rombelSiswa->opsiRombelTahunAjaranAktif();
    }

    /**
     * Siswa aktif anggota rombel (rombel tahun ajaran aktif), urut nama lalu
     * NIS (sebagai angka), lalu id.
     *
     * @return Collection<int, Siswa>
     *
     * @throws ValidationException
     */
    public function siswaAktifBerurut(int $rombelId): Collection
    {
        $penempatan = $this->rombelSiswa->queryAnggota($this->rombelAktif($rombelId))
            ->whereHas('siswa', fn (Builder $siswa): Builder => $siswa->where('status', StatusSiswa::Aktif->value))
            ->orderByRaw("LPAD((select siswa.nis from siswa where siswa.id = penempatan_rombel.siswa_id), 20, '0')")
            ->orderBy('penempatan_rombel.siswa_id')
            ->get();

        return new Collection($penempatan->map(fn (PenempatanRombel $baris): Siswa => $baris->siswa)->all());
    }

    /**
     * @return list<BarisDaftarUid>
     *
     * @throws ValidationException
     */
    public function daftarRombel(int $rombelId): array
    {
        $siswaAktif = $this->siswaAktifBerurut($rombelId);

        $uid = [];
        $punyaQr = [];

        foreach (KartuPresensi::query()
            ->whereIn('siswa_id', $siswaAktif->modelKeys())
            ->whereNull('dinonaktifkan_pada')
            ->get(['siswa_id', 'jenis', 'kode']) as $kartu) {
            if ($kartu->jenis === JenisKartu::Qr) {
                $punyaQr[(int) $kartu->siswa_id] = true;
            } else {
                $uid[(int) $kartu->siswa_id] = $kartu->kode;
            }
        }

        return $siswaAktif
            ->map(fn (Siswa $siswa): BarisDaftarUid => new BarisDaftarUid(
                (int) $siswa->getKey(),
                $siswa->user->name,
                $siswa->nis,
                $uid[(int) $siswa->getKey()] ?? null,
                $punyaQr[(int) $siswa->getKey()] ?? false,
            ))
            ->values()
            ->all();
    }

    /**
     * Id siswa berikutnya di daftar rombel yang belum punya UID RFID aktif,
     * sesudah $setelahSiswaId, atau null kalau sudah tidak ada.
     *
     * @throws ValidationException
     */
    public function siswaBerikutnyaTanpaUid(int $rombelId, int $setelahSiswaId): ?int
    {
        $daftar = $this->daftarRombel($rombelId);
        $mulai = 0;

        foreach ($daftar as $urutan => $baris) {
            if ($baris->siswaId === $setelahSiswaId) {
                $mulai = $urutan + 1;

                break;
            }
        }

        foreach (array_slice($daftar, $mulai) as $baris) {
            if ($baris->uidAktif === null) {
                return $baris->siswaId;
            }
        }

        return null;
    }

    /**
     * Siswa pemilik kartu QR aktif yang dibaca dari stiker. Dengan $rombelId,
     * siswa harus anggota rombel itu.
     *
     * @throws ValidationException
     */
    public function pilihDariQr(string $bacaan, ?int $rombelId = null): Siswa
    {
        $qr = KodeKartu::bentukQr($bacaan);

        if ($qr === null) {
            throw $this->ditolak('Bacaan ini bukan kode QR kartu sistem. Tempelkan stiker QR, bukan kartu RFID.');
        }

        $kartu = $this->pengenalKartu->kenali($qr)->kartu;

        if ($kartu === null) {
            throw $this->ditolak('Kode QR ini tidak dikenal.');
        }

        if (! $kartu->aktif()) {
            throw $this->ditolak('Kode QR ini sudah tidak berlaku (stiker lama). Pakai stiker QR yang terbaru.');
        }

        if ($kartu->ptk !== null) {
            throw $this->ditolak("Kode QR ini milik guru/staf {$this->keteranganPemegang->nama($kartu->ptk)}, bukan siswa.");
        }

        $siswa = $kartu->siswa;

        if ($siswa === null) {
            throw $this->ditolak('Kode QR ini tidak dikenal.');
        }

        $nama = $this->keteranganPemegang->nama($siswa);

        if ($siswa->status !== StatusSiswa::Aktif) {
            throw $this->ditolak("{$nama} berstatus {$siswa->status->label()}, jadi tidak bisa dipilih.");
        }

        if ($rombelId !== null) {
            $rombel = $this->rombelAktif($rombelId);

            if (! $this->rombelSiswa->queryAnggota($rombel)->where('penempatan_rombel.siswa_id', $siswa->getKey())->exists()) {
                throw $this->ditolak("{$nama} bukan anggota rombel {$rombel->nama}.");
            }
        }

        return $siswa;
    }

    /**
     * @throws ValidationException
     */
    private function rombelAktif(int $rombelId): Rombel
    {
        if (! array_key_exists($rombelId, $this->pilihanRombel())) {
            throw ValidationException::withMessages(['rombel_id' => 'Rombel ini bukan rombel tahun ajaran aktif.']);
        }

        return Rombel::query()->findOrFail($rombelId);
    }

    private function ditolak(string $pesan): ValidationException
    {
        return ValidationException::withMessages(['bacaan' => $pesan]);
    }
}
