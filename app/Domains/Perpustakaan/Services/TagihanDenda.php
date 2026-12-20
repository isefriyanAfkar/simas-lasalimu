<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu-satunya pembaca daftar tagihan denda untuk layar Denda, hanya
 * membaca dan hanya untuk Petugas Perpustakaan. Layar tidak pernah
 * meng-query tabel denda_perpustakaan sendiri. Daftar memuat semua status
 * dan semua tahun ajaran (saringan status ada di layar), yang terbaru di
 * atas; peminjam dan buku dimuat sekaligus dari pinjamannya. Penulisan
 * (lunas, bebas) hanya lewat DendaService.
 */
class TagihanDenda
{
    public function __construct(private PetugasPerpustakaan $petugas) {}

    /**
     * @return Builder<DendaPerpustakaan>
     *
     * @throws AuthorizationException
     */
    public function query(User $pelaku): Builder
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Perpustakaan yang boleh melihat tagihan denda.');
        }

        return DendaPerpustakaan::query()
            ->with(['pinjaman.buku', 'pinjaman.siswa.user', 'pinjaman.ptk.user'])
            ->orderByDesc('id');
    }

    /**
     * Nama peminjam sebuah tagihan: siswa atau PTK pemilik pinjamannya.
     */
    public function namaPeminjam(DendaPerpustakaan $denda): string
    {
        return $denda->pinjaman->siswa->user->name ?? $denda->pinjaman->ptk->nama_lengkap ?? '-';
    }
}
