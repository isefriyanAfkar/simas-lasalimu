<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('catatan_kesehatan.penutupan_gerbang_terakhir', null);
        $this->migrator->add('catatan_kesehatan.penutupan_gagal_pada', null);
        $this->migrator->add('catatan_kesehatan.penutupan_gagal_jenis', null);
        $this->migrator->add('catatan_kesehatan.penutupan_gagal_pesan', null);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('catatan_kesehatan.penutupan_gerbang_terakhir');
        $this->migrator->deleteIfExists('catatan_kesehatan.penutupan_gagal_pada');
        $this->migrator->deleteIfExists('catatan_kesehatan.penutupan_gagal_jenis');
        $this->migrator->deleteIfExists('catatan_kesehatan.penutupan_gagal_pesan');
    }
};
