<?php

namespace App\Domains\Foundation\Services;

/**
 * PTK yang boleh menjadi Petugas Persuratan di Pengaturan Sekolah, tanpa
 * membuat Foundation bergantung pada People (People sudah memakai
 * Foundation). People yang mengisinya
 * (App\Domains\People\Services\PetugasPersuratanDariPtk, diikat di
 * AppServiceProvider). Beda dengan CalonPembinaKesiswaan: guru maupun
 * tendik, asal berstatus aktif.
 */
interface CalonPetugasPersuratan
{
    /**
     * PTK berstatus aktif (guru atau tendik), urut nama.
     *
     * @return array<int, string> id PTK => nama lengkap bergelar
     */
    public function pilihan(): array;

    /**
     * Apakah PTK $ptkId ada dan berstatus aktif, guru atau tendik.
     */
    public function aktif(int $ptkId): bool;

    /**
     * Nama lengkap bergelar PTK $ptkId, aktif atau tidak; null kalau tidak
     * ada.
     */
    public function namaLengkap(int $ptkId): ?string;
}
