<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Tanggal pertama poin otomatis (alpa, terlambat, bolos) berlaku
 * (PoinOtomatisService). Kosong berarti poin otomatis belum berlaku sama
 * sekali, jadi pemasangan tidak menghasilkan poin mendadak.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('presensi.poin_mulai_berlaku', null);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('presensi.poin_mulai_berlaku');
    }
};
