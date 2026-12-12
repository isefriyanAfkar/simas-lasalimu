<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Pembina Kesiswaan (PTK berjenis guru) di Pengaturan Sekolah, kosong
 * sampai diisi super admin.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('sekolah.pembina_kesiswaan_ptk_id', null);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('sekolah.pembina_kesiswaan_ptk_id');
    }
};
