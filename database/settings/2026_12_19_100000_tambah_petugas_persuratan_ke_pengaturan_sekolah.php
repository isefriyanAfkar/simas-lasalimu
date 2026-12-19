<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Petugas Persuratan (satu atau lebih PTK aktif, guru maupun tendik) di
 * Pengaturan Sekolah, daftar kosong sampai diisi super admin.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('sekolah.petugas_persuratan_ptk_ids', []);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('sekolah.petugas_persuratan_ptk_ids');
    }
};
