<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Pengaturan Buku Tamu: formulir publik dibuka (awal) atau ditutup sementara
 * oleh operator.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('bukutamu.formulir_dibuka', true);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('bukutamu.formulir_dibuka');
    }
};
