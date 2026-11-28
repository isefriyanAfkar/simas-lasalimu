<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('sekolah.zona_waktu', 'Asia/Makassar');
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('sekolah.zona_waktu');
    }
};
