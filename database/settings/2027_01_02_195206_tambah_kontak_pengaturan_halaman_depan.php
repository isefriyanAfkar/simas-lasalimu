<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Nomor WhatsApp dan jam layanan di Pengaturan Halaman Depan, awalnya kosong.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('halaman_depan.whatsapp', null);
        $this->migrator->add('halaman_depan.jam_layanan', null);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('halaman_depan.whatsapp');
        $this->migrator->deleteIfExists('halaman_depan.jam_layanan');
    }
};
