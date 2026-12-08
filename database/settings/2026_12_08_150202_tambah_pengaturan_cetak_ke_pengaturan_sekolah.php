<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Pengaturan cetak di Pengaturan Sekolah: kepala sekolah (PTK), tempat
 * tanda tangan, baris kop instansi, dan logo instansi. Semuanya kosong
 * sampai diisi super admin.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('sekolah.kepala_sekolah_ptk_id', null);
        $this->migrator->add('sekolah.tempat_tanda_tangan', null);
        $this->migrator->add('sekolah.kop_instansi', []);
        $this->migrator->add('sekolah.logo_instansi', null);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('sekolah.kepala_sekolah_ptk_id');
        $this->migrator->deleteIfExists('sekolah.tempat_tanda_tangan');
        $this->migrator->deleteIfExists('sekolah.kop_instansi');
        $this->migrator->deleteIfExists('sekolah.logo_instansi');
    }
};
