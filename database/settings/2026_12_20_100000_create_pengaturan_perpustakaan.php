<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Pengaturan Perpustakaan: Petugas Perpustakaan (PTK aktif, guru maupun
 * tendik; kosong sampai operator memilih) dan batas pinjam perorangan
 * siswa dalam hari (awal 7).
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('perpustakaan.petugas_ptk_ids', []);
        $this->migrator->add('perpustakaan.batas_pinjam_siswa_hari', 7);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('perpustakaan.petugas_ptk_ids');
        $this->migrator->deleteIfExists('perpustakaan.batas_pinjam_siswa_hari');
    }
};
