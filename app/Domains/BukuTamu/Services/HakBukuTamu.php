<?php

namespace App\Domains\BukuTamu\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;

/**
 * Sumber tunggal hak Buku Tamu. Daftar dan rekap: operator (izin
 * ViewAny:BukuTamu; super admin lewat Gate::before) dan kepala sekolah yang
 * sedang menjabat (PengaturanSekolah, dibaca lewat DokumenResmiService).
 * Mengubah golongan dan menandai sampah: hanya Update:BukuTamu (operator);
 * kepala sekolah baca saja. Akun nonaktif tidak boleh apa pun.
 */
class HakBukuTamu
{
    public function bolehMelihat(User $akun): bool
    {
        return $akun->status_aktif && ($akun->can('ViewAny:BukuTamu') || $this->adalahKepalaSekolah($akun));
    }

    public function bolehMengelola(User $akun): bool
    {
        return $akun->status_aktif && $akun->can('Update:BukuTamu');
    }

    public function adalahKepalaSekolah(User $akun): bool
    {
        return $akun->status_aktif && app(DokumenResmiService::class)->akunKepalaSekolah($akun);
    }
}
