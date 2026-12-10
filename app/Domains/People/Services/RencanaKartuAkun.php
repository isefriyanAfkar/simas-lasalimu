<?php

namespace App\Domains\People\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KataSandiSementara;
use Carbon\CarbonImmutable;

/**
 * Hasil AkunPtkService::rencana: akun yang akan diberi kartu, akun yang
 * dilewati beserta alasannya, berapa di antara akun itu yang sudah aktif
 * dipakai, dan tanggal cetak kartu yang masih berlaku.
 */
final readonly class RencanaKartuAkun
{
    /**
     * @param  list<User>  $akun
     * @param  list<array{nama: string, alasan: string}>  $dilewati
     * @param  list<CarbonImmutable>  $tanggalCetakKartuMasihBerlaku  satu per akun yang kartunya masih berlaku
     */
    public function __construct(
        public array $akun,
        public array $dilewati,
        public int $sudahPernahMasuk,
        public array $tanggalCetakKartuMasihBerlaku = [],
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

    /**
     * Peringatan terpisah kalau pilihan memuat akun yang kartunya masih
     * berlaku, dengan tanggal cetaknya; null kalau tidak ada.
     */
    public function peringatanKartuMasihBerlaku(): ?string
    {
        if ($this->tanggalCetakKartuMasihBerlaku === []) {
            return null;
        }

        return KataSandiSementara::peringatanKartuMasihBerlaku(count($this->tanggalCetakKartuMasihBerlaku).' akun', $this->tanggalCetakKartuMasihBerlaku);
    }
}
