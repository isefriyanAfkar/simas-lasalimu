<?php

namespace App\Domains\Foundation\Services;

/**
 * Guru dan staf yang boleh menjadi kepala sekolah di Pengaturan Sekolah,
 * tanpa membuat Foundation bergantung pada People (People sudah memakai
 * Foundation). People yang mengisinya
 * (App\Domains\People\Services\KepalaSekolahDariPtk, diikat di
 * AppServiceProvider). Sementara sampai ada riwayat jabatan di langkah
 * verifikasi dokumen.
 */
interface CalonKepalaSekolah
{
    /**
     * Guru dan staf berstatus aktif, urut nama.
     *
     * @return array<int, string> id PTK => nama lengkap bergelar
     */
    public function pilihan(): array;

    /**
     * Apakah PTK $ptkId ada dan berstatus aktif.
     */
    public function aktif(int $ptkId): bool;

    /**
     * Nama lengkap bergelar PTK $ptkId, aktif atau tidak; null kalau tidak
     * ada.
     */
    public function namaLengkap(int $ptkId): ?string;
}
