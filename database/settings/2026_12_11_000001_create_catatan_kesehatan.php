<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('catatan_kesehatan.jadwal_terakhir', null);
        $this->migrator->add('catatan_kesehatan.penutupan_jurnal_terakhir', null);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('catatan_kesehatan.jadwal_terakhir');
        $this->migrator->deleteIfExists('catatan_kesehatan.penutupan_jurnal_terakhir');
    }
};
