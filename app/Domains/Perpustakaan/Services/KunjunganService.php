<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\TujuanKunjungan;
use App\Domains\Perpustakaan\Models\Kunjungan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya jalan menulis kunjungan perpustakaan (tabel
 * kunjungan_perpustakaan).
 *
 * - Hanya Petugas Perpustakaan yang mencatat, mencari, dan membatalkan
 *   (PetugasPerpustakaan::akunAdalahPetugas).
 * - Kartu dikenali lewat PengenalPeminjam; penolakannya diteruskan di
 *   kolom kartu. Tanpa kartu, petugas memilih nama dari cariPengunjung.
 * - Orang yang sama tidak dicatat lagi kurang dari 30 menit sesudah
 *   kunjungannya yang masih berlaku. Pemeriksaannya berjalan di dalam
 *   transaksi di bawah kunci baris orangnya (lockForUpdate pada siswa atau
 *   ptk), jadi dua tap bersamaan menghasilkan satu catatan. Tap yang ditolak
 *   tidak menulis apa pun dan tidak menggeser jendela. Kunjungan yang
 *   dibatalkan tidak dihitung.
 * - Rombel dan tahun ajaran siswa disalin saat dicatat (rombel lewat
 *   RombelSiswa, tahun ajaran lewat PeriodeAkademik); PTK hanya punya tahun
 *   ajaran. Waktu dan tanggal dari WaktuSekolah, tidak bisa diisi.
 * - Pembatalan hanya untuk catatan hari ini yang belum batal; barisnya
 *   tidak dihapus.
 * - Log aktivitas hanya memuat id orang, tujuan, dan waktu.
 */
class KunjunganService
{
    public const string LOG_NAME = 'perpustakaan';

    public const int JEDA_MENIT = 30;

    private const int ATTEMPTS = 3;

    private const int BATAS_HASIL_CARI = 20;

    public function __construct(
        private PetugasPerpustakaan $petugas,
        private PengenalPeminjam $pengenal,
        private PeriodeAkademik $periodeAkademik,
        private RombelSiswa $rombelSiswa,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException kolom kartu bila kartu atau pemegangnya ditolak
     */
    public function catatDariKartu(User $pelaku, string $dibaca, TujuanKunjungan $tujuan): HasilKunjungan
    {
        $this->pastikanPetugas($pelaku);

        $dikenali = $this->pengenal->kenali($dibaca);

        if ($dikenali->siswa !== null) {
            return $this->catatSiswa($pelaku, $dikenali->siswa, $tujuan, 'kartu');
        }

        if ($dikenali->ptk !== null) {
            return $this->catatPtk($pelaku, $dikenali->ptk, $tujuan, 'kartu');
        }

        throw $this->galat('kartu', $dikenali->pesanPenolakan ?? 'Kartu tidak dikenal.');
    }

    /**
     * Mencatat dari pilihan nama (kunci "siswa:{id}" atau "ptk:{id}" dari
     * cariPengunjung), untuk pengunjung yang tidak membawa kartu.
     *
     * @throws AuthorizationException
     * @throws ValidationException kolom pengunjung bila kunci atau orangnya ditolak
     */
    public function catatDariPilihan(User $pelaku, string $kunci, TujuanKunjungan $tujuan): HasilKunjungan
    {
        $this->pastikanPetugas($pelaku);

        if (preg_match('/^(siswa|ptk):(\d+)$/', $kunci, $cocok) !== 1) {
            throw $this->galat('pengunjung', 'Pilihan pengunjung tidak dikenal.');
        }

        $id = (int) $cocok[2];

        if ($cocok[1] === 'siswa') {
            $siswa = Siswa::query()->find($id);

            return $siswa !== null
                ? $this->catatSiswa($pelaku, $siswa, $tujuan, 'pengunjung')
                : throw $this->galat('pengunjung', 'Siswa tidak ditemukan.');
        }

        $ptk = Ptk::query()->find($id);

        return $ptk !== null
            ? $this->catatPtk($pelaku, $ptk, $tujuan, 'pengunjung')
            : throw $this->galat('pengunjung', 'Guru atau staf tidak ditemukan.');
    }

    /**
     * Membatalkan kunjungan hari ini yang belum batal.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function batal(User $pelaku, Kunjungan $kunjungan): void
    {
        $this->pastikanPetugas($pelaku);

        DB::transaction(function () use ($pelaku, $kunjungan): void {
            $segar = Kunjungan::query()->lockForUpdate()->findOrFail($kunjungan->getKey());

            if ($segar->dibatalkan_pada !== null) {
                throw $this->galat('kunjungan', 'Kunjungan ini sudah dibatalkan.');
            }

            if ($segar->tanggal->toDateString() !== $this->waktuSekolah->hariIni()) {
                throw $this->galat('kunjungan', 'Hanya kunjungan hari ini yang boleh dibatalkan.');
            }

            $segar->forceFill([
                'dibatalkan_pada' => $this->waktuSekolah->sekarang(),
                'dibatalkan_oleh' => $pelaku->getKey(),
            ])->save();

            activity(self::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($segar)
                ->event(AksiPerpustakaan::KunjunganDibatalkan->value)
                ->withChanges(['attributes' => [
                    'siswa_id' => $segar->siswa_id,
                    'ptk_id' => $segar->ptk_id,
                    'tujuan' => $segar->tujuan->value,
                ]])
                ->log(AksiPerpustakaan::KunjunganDibatalkan->label());
        }, self::ATTEMPTS);
    }

    /**
     * Pilihan pengunjung tanpa kartu: siswa dan guru atau staf yang aktif,
     * menurut nama (siswa juga menurut NIS). Kunci "siswa:{id}" atau
     * "ptk:{id}", siswa lebih dulu.
     *
     * @return array<string, string> kunci => label
     *
     * @throws AuthorizationException
     */
    public function cariPengunjung(User $pelaku, string $kata): array
    {
        $this->pastikanPetugas($pelaku);

        $kata = trim($kata);

        if (mb_strlen($kata) < 2) {
            return [];
        }

        $pola = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $kata).'%';
        $hasil = [];

        $siswa = Siswa::query()
            ->with('user')
            ->where('status', StatusSiswa::Aktif->value)
            ->whereHas('user', fn (Builder $user): Builder => $user->where('status_aktif', true))
            ->where(fn (Builder $cari): Builder => $cari
                ->where('nis', 'like', $pola)
                ->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', $pola)))
            ->get()
            ->sortBy(fn (Siswa $baris): string => $baris->user->name)
            ->take(self::BATAS_HASIL_CARI);

        foreach ($siswa as $baris) {
            $hasil['siswa:'.$baris->getKey()] = "{$baris->user->name} (siswa)";
        }

        $ptk = Ptk::query()
            ->with('user')
            ->where('status', StatusPtk::Aktif->value)
            ->whereHas('user', fn (Builder $user): Builder => $user->where('status_aktif', true)->where('name', 'like', $pola))
            ->get()
            ->sortBy(fn (Ptk $baris): string => $baris->user->name)
            ->take(self::BATAS_HASIL_CARI);

        foreach ($ptk as $baris) {
            $hasil['ptk:'.$baris->getKey()] = "{$baris->nama_lengkap} (guru/staf)";
        }

        return $hasil;
    }

    /**
     * Kunjungan hari ini yang belum dibatalkan, terbaru di atas, untuk
     * tabel di layar.
     *
     * @return Builder<Kunjungan>
     *
     * @throws AuthorizationException
     */
    public function queryHariIni(User $pelaku): Builder
    {
        $this->pastikanPetugas($pelaku);

        return Kunjungan::query()
            ->with(['siswa.user', 'ptk.user', 'rombel'])
            ->where('tanggal', $this->waktuSekolah->hariIni())
            ->whereNull('dibatalkan_pada')
            ->orderByDesc('waktu')
            ->orderByDesc('id');
    }

    private function catatSiswa(User $pelaku, Siswa $siswa, TujuanKunjungan $tujuan, string $kolom): HasilKunjungan
    {
        return DB::transaction(function () use ($pelaku, $siswa, $tujuan, $kolom): HasilKunjungan {
            $tahunAjaran = $this->tahunAjaranAktif($kolom);
            $segar = Siswa::query()->with('user')->lockForUpdate()->findOrFail($siswa->getKey());

            if ($segar->status !== StatusSiswa::Aktif || ! $segar->user->status_aktif) {
                throw $this->galat($kolom, 'Pemilik kartu tidak berstatus aktif.');
            }

            $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($segar);

            if ($rombel === null) {
                throw $this->galat($kolom, 'Siswa belum punya rombel di tahun ajaran aktif.');
            }

            return $this->simpan(
                $pelaku,
                'siswa_id',
                (int) $segar->getKey(),
                $tujuan,
                $tahunAjaran,
                $rombel,
                $segar->user->name,
                'Siswa '.$rombel->nama,
            );
        }, self::ATTEMPTS);
    }

    private function catatPtk(User $pelaku, Ptk $ptk, TujuanKunjungan $tujuan, string $kolom): HasilKunjungan
    {
        return DB::transaction(function () use ($pelaku, $ptk, $tujuan, $kolom): HasilKunjungan {
            $tahunAjaran = $this->tahunAjaranAktif($kolom);
            $segar = Ptk::query()->with('user')->lockForUpdate()->findOrFail($ptk->getKey());

            if ($segar->status !== StatusPtk::Aktif || ! $segar->user->status_aktif) {
                throw $this->galat($kolom, 'Pemilik kartu tidak berstatus aktif.');
            }

            return $this->simpan(
                $pelaku,
                'ptk_id',
                (int) $segar->getKey(),
                $tujuan,
                $tahunAjaran,
                null,
                $segar->nama_lengkap,
                'Guru/staf',
            );
        }, self::ATTEMPTS);
    }

    /**
     * Dipanggil sesudah baris orangnya terkunci: bila ia sudah punya
     * kunjungan yang berlaku kurang dari JEDA_MENIT menit lalu, tidak ada
     * yang ditulis.
     */
    private function simpan(
        User $pelaku,
        string $kolomOrang,
        int $idOrang,
        TujuanKunjungan $tujuan,
        TahunAjaran $tahunAjaran,
        ?Rombel $rombel,
        string $nama,
        string $keterangan,
    ): HasilKunjungan {
        $sekarang = $this->waktuSekolah->sekarang();
        $batas = $sekarang->subMinutes(self::JEDA_MENIT);

        $sebelumnya = Kunjungan::query()
            ->where($kolomOrang, $idOrang)
            ->whereNull('dibatalkan_pada')
            ->where('waktu', '>', $batas->format('Y-m-d H:i:s'))
            ->orderByDesc('waktu')
            ->first();

        if ($sebelumnya !== null) {
            $pukul = $sebelumnya->waktu->format('H.i');

            return new HasilKunjungan(false, $sebelumnya, $nama, $keterangan, $pukul, "Sudah tercatat pukul {$pukul}");
        }

        $kunjungan = Kunjungan::create([
            $kolomOrang => $idOrang,
            'rombel_id' => $rombel?->getKey(),
            'tahun_ajaran_id' => $tahunAjaran->getKey(),
            'tujuan' => $tujuan,
            'tanggal' => $this->waktuSekolah->hariIni(),
            'waktu' => $sekarang,
            'dicatat_oleh' => $pelaku->getKey(),
        ]);

        activity(self::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($kunjungan)
            ->event(AksiPerpustakaan::KunjunganDicatat->value)
            ->withChanges(['attributes' => [
                'siswa_id' => $kunjungan->siswa_id,
                'ptk_id' => $kunjungan->ptk_id,
                'tujuan' => $tujuan->value,
                'waktu' => $sekarang->format('Y-m-d H:i:s'),
            ]])
            ->log(AksiPerpustakaan::KunjunganDicatat->label());

        $pukul = $sekarang->format('H.i');

        return new HasilKunjungan(true, $kunjungan, $nama, $keterangan, $pukul, "Selamat datang, tercatat pukul {$pukul}");
    }

    private function tahunAjaranAktif(string $kolom): TahunAjaran
    {
        return $this->periodeAkademik->tahunAjaranAktif()
            ?? throw $this->galat($kolom, 'Belum ada tahun ajaran aktif. Minta operator mengaktifkan tahun ajaran di menu Tahun Ajaran.');
    }

    private function galat(string $kolom, string $pesan): ValidationException
    {
        return ValidationException::withMessages([$kolom => $pesan]);
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanPetugas(User $pelaku): void
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Perpustakaan yang boleh mencatat kunjungan.');
        }
    }
}
