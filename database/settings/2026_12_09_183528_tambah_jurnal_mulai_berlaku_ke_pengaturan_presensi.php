<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Tanggal pertama jurnal mengajar ditutup (PenutupanJurnalService). Kosong
 * berarti belum ada penutupan jurnal.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('presensi.jurnal_mulai_berlaku', null);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('presensi.jurnal_mulai_berlaku');
    }
};
