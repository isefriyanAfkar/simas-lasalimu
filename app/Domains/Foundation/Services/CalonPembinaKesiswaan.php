<?php

namespace App\Domains\Foundation\Services;

/**
 * Guru yang boleh menjadi Pembina Kesiswaan di Pengaturan Sekolah, tanpa
 * membuat Foundation bergantung pada People (People sudah memakai
 * Foundation). People yang mengisinya
 * (App\Domains\People\Services\PembinaKesiswaanDariPtk, diikat di
 * AppServiceProvider). Beda dengan CalonKepalaSekolah: hanya guru (bukan
 * tendik) yang berstatus aktif.
 */
interface CalonPembinaKesiswaan
{
    /**
     * Guru berstatus aktif, urut nama.
     *
     * @return array<int, string> id PTK => nama lengkap bergelar
     */
    public function pilihan(): array;

    /**
     * Apakah PTK $ptkId ada dan guru berstatus aktif.
     */
    public function aktif(int $ptkId): bool;

    /**
     * Nama lengkap bergelar PTK $ptkId, aktif atau tidak; null kalau tidak
     * ada.
     */
    public function namaLengkap(int $ptkId): ?string;
}
