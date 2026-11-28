<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('presensi.mulai_berlaku', null);
        $this->migrator->add('presensi.format_rfid', 'desimal');
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('presensi.mulai_berlaku');
        $this->migrator->deleteIfExists('presensi.format_rfid');
    }
};
