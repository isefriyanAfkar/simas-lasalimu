<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Menghapus format_rfid dari pengaturan presensi. Kode kartu RFID kini
 * selalu UID sepuluh angka (KodeKartu::periksaUid), jadi format pembaca tidak
 * perlu diatur lagi.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->deleteIfExists('presensi.format_rfid');
    }

    public function down(): void
    {
        $this->migrator->add('presensi.format_rfid', 'desimal');
    }
};
