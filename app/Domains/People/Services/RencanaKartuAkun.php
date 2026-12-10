<?php

namespace App\Domains\People\Services;

use App\Domains\Foundation\Models\User;

/**
 * Hasil AkunPtkService::rencana: akun yang akan diberi kartu, akun yang
 * dilewati beserta alasannya, dan berapa di antara akun itu yang sudah
 * pernah masuk.
 */
final readonly class RencanaKartuAkun
{
    /**
     * @param  list<User>  $akun
     * @param  list<array{nama: string, alasan: string}>  $dilewati
     */
    public function __construct(
        public array $akun,
        public array $dilewati,
        public int $sudahPernahMasuk,
    ) {}

    /**
     * Peringatan terpisah untuk dialog konfirmasi kalau pilihan memuat akun
     * yang sudah aktif dipakai; null kalau tidak ada.
     */
    public function peringatan(): ?string
    {
        if ($this->sudahPernahMasuk === 0) {
            return null;
        }

        return "{$this->sudahPernahMasuk} akun sudah aktif dipakai. Pemiliknya akan keluar dari semua perangkat dan tidak bisa masuk sampai menerima kartu baru.";
    }
}
