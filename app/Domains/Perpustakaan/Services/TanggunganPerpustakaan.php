<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\People\Services\TanggunganSebelumKeluar;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Tanggungan perpustakaan seorang siswa atau PTK (P-19): pinjaman berstatus
 * Dipinjam dari semua tahun ajaran, sebagai kalimat siap tampil, misalnya
 * "2 buku belum dikembalikan: Matematika X (jatuh tempo 3 Januari 2027), ...".
 * Daftar kosong berarti tidak ada tanggungan. Diikat sebagai pengisi kontrak
 * TanggunganSebelumKeluar (People) di AppServiceProvider; hanya membaca dan
 * tidak pernah menolak atau mengubah pinjaman. Denda belum dibayar (putaran
 * 2) kelak ditambahkan di sini.
 *
 * Untuk halaman Cek tanggungan (khusus Petugas Perpustakaan): cariPeminjam
 * mencari siswa dan PTK menurut nama apa pun statusnya, karena siswa yang
 * sudah keluar tetap bisa menanggung pinjaman; peminjamDariKartu mengenali
 * kartu lewat PengenalPeminjam (kartu dan pemegang nonaktif ditolak). Peminjam
 * dirujuk dengan kunci "siswa:{id}" atau "ptk:{id}".
 */
class TanggunganPerpustakaan implements TanggunganSebelumKeluar
{
    private const int BATAS_HASIL_CARI = 20;

    public function __construct(
        private PengenalPeminjam $pengenal,
        private PetugasPerpustakaan $petugas,
    ) {}

    public function untukSiswa(Siswa $siswa): array
    {
        return $this->kalimat($this->terbuka('siswa_id', (int) $siswa->getKey())->get());
    }

    public function untukPtk(Ptk $ptk): array
    {
        return $this->kalimat($this->terbuka('ptk_id', (int) $ptk->getKey())->get());
    }

    /**
     * @return array<string, string> kunci peminjam => label
     *
     * @throws AuthorizationException
     */
    public function cariPeminjam(User $pelaku, string $kata): array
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
            ->whereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', $pola))
            ->get()
            ->sortBy(fn (Siswa $baris): string => $baris->user->name)
            ->take(self::BATAS_HASIL_CARI);

        foreach ($siswa as $baris) {
            $keterangan = $baris->status === StatusSiswa::Aktif ? 'siswa' : 'siswa, '.mb_strtolower($baris->status->label());
            $hasil['siswa:'.$baris->getKey()] = "{$baris->user->name} ({$keterangan})";
        }

        $ptk = Ptk::query()
            ->with('user')
            ->whereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', $pola))
            ->get()
            ->sortBy(fn (Ptk $baris): string => $baris->user->name)
            ->take(self::BATAS_HASIL_CARI);

        foreach ($ptk as $baris) {
            $hasil['ptk:'.$baris->getKey()] = "{$baris->nama_lengkap} (guru/staf)";
        }

        return $hasil;
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException kolom kartu bila kartu atau pemegangnya ditolak
     */
    public function peminjamDariKartu(User $pelaku, string $dibaca): string
    {
        $this->pastikanPetugas($pelaku);

        $dikenali = $this->pengenal->kenali($dibaca);

        if ($dikenali->siswa !== null) {
            return 'siswa:'.$dikenali->siswa->getKey();
        }

        if ($dikenali->ptk !== null) {
            return 'ptk:'.$dikenali->ptk->getKey();
        }

        throw ValidationException::withMessages(['kartu' => $dikenali->pesanPenolakan ?? 'Kartu tidak dikenal.']);
    }

    /**
     * Kunci peminjam dari isian halaman: kartu yang dipindai didahulukan,
     * kalau kosong dipakai pilihan nama.
     */
    public function tentukanPeminjam(User $pelaku, ?string $kartu, ?string $peminjam): string
    {
        $this->pastikanPetugas($pelaku);

        $kartu = trim((string) $kartu);

        if ($kartu !== '') {
            return $this->peminjamDariKartu($pelaku, $kartu);
        }

        $peminjam = trim((string) $peminjam);

        if ($peminjam === '') {
            throw ValidationException::withMessages(['kartu' => 'Pindai kartu atau pilih nama peminjam.']);
        }

        $this->peminjam($peminjam);

        return $peminjam;
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function namaPeminjam(User $pelaku, string $kunci): string
    {
        $this->pastikanPetugas($pelaku);

        $peminjam = $this->peminjam($kunci);

        return $peminjam instanceof Siswa ? $peminjam->user->name : $peminjam->nama_lengkap;
    }

    /**
     * @return list<string>
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function tanggunganPeminjam(User $pelaku, string $kunci): array
    {
        $this->pastikanPetugas($pelaku);

        $peminjam = $this->peminjam($kunci);

        return $peminjam instanceof Siswa ? $this->untukSiswa($peminjam) : $this->untukPtk($peminjam);
    }

    /**
     * @return Builder<Pinjaman>
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function queryPinjamanTerbuka(User $pelaku, ?string $kunci): Builder
    {
        $this->pastikanPetugas($pelaku);

        if ($kunci === null) {
            return Pinjaman::query()->whereKey([]);
        }

        $peminjam = $this->peminjam($kunci);

        return $peminjam instanceof Siswa
            ? $this->terbuka('siswa_id', (int) $peminjam->getKey())
            : $this->terbuka('ptk_id', (int) $peminjam->getKey());
    }

    /**
     * @return Builder<Pinjaman>
     */
    private function terbuka(string $kolom, int $id): Builder
    {
        return Pinjaman::query()
            ->with(['buku', 'rombel.tahunAjaran'])
            ->where($kolom, $id)
            ->where('status', StatusPinjaman::Dipinjam->value)
            ->orderBy('jatuh_tempo')
            ->orderBy('id');
    }

    /**
     * @param  iterable<Pinjaman>  $pinjaman
     * @return list<string>
     */
    private function kalimat(iterable $pinjaman): array
    {
        $bagian = [];

        foreach ($pinjaman as $baris) {
            $tanggal = $baris->jatuh_tempo->locale('id')->translatedFormat('j F Y');
            $bagian[] = "{$baris->buku->judul} (jatuh tempo {$tanggal})";
        }

        if ($bagian === []) {
            return [];
        }

        return [count($bagian).' buku belum dikembalikan: '.implode(', ', $bagian).'.'];
    }

    /**
     * @throws ValidationException
     */
    private function peminjam(string $kunci): Siswa|Ptk
    {
        if (preg_match('/^(siswa|ptk):(\d+)$/', $kunci, $cocok) === 1) {
            $peminjam = $cocok[1] === 'siswa'
                ? Siswa::query()->with('user')->find((int) $cocok[2])
                : Ptk::query()->with('user')->find((int) $cocok[2]);

            if ($peminjam !== null) {
                return $peminjam;
            }
        }

        throw ValidationException::withMessages(['peminjam' => 'Peminjam tidak ditemukan.']);
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanPetugas(User $pelaku): void
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Perpustakaan yang boleh memeriksa tanggungan.');
        }
    }
}
