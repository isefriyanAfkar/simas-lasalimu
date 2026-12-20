<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Pengaturan denda perpustakaan: tarif terlambat per hari (awal 1.000),
 * nominal hilang (50.000) dan rusak (15.000), serta tanggal pertama denda
 * terlambat berlaku. denda_mulai_berlaku kosong berarti denda terlambat
 * belum berlaku sama sekali, jadi pinjaman yang sudah terlambat sebelum
 * modul dipasang tidak tiba-tiba didenda (pola poin_mulai_berlaku).
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('perpustakaan.denda_terlambat_per_hari', 1000);
        $this->migrator->add('perpustakaan.denda_hilang', 50000);
        $this->migrator->add('perpustakaan.denda_rusak', 15000);
        $this->migrator->add('perpustakaan.denda_mulai_berlaku', null);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('perpustakaan.denda_terlambat_per_hari');
        $this->migrator->deleteIfExists('perpustakaan.denda_hilang');
        $this->migrator->deleteIfExists('perpustakaan.denda_rusak');
        $this->migrator->deleteIfExists('perpustakaan.denda_mulai_berlaku');
    }
};
