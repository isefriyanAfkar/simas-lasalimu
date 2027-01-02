<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Pengaturan Halaman Depan: semua isian awalnya kosong dan pendaftaran
 * awalnya mati, sehingga tidak ada teks contoh yang bisa tampil.
 */
return new class extends SettingsMigration
{
    private const array KOSONG = [
        'slide1_judul', 'slide1_teks', 'slide1_foto', 'slide1_foto_keterangan', 'slide1_tombol_teks', 'slide1_tombol_tautan',
        'slide2_judul', 'slide2_teks', 'slide2_foto', 'slide2_foto_keterangan', 'slide2_tombol_teks', 'slide2_tombol_tautan',
        'slide3_judul', 'slide3_teks', 'slide3_foto', 'slide3_foto_keterangan', 'slide3_tombol_teks', 'slide3_tombol_tautan',
        'sambutan_teks', 'sambutan_teks_kepsek_ptk_id', 'sambutan_foto', 'sambutan_foto_kepsek_ptk_id',
        'pendaftaran_tanggal_mulai', 'pendaftaran_tanggal_selesai', 'pendaftaran_keterangan', 'pendaftaran_tautan',
        'pendaftaran_foto', 'pendaftaran_foto_keterangan',
        'tautan_peta',
    ];

    public function up(): void
    {
        $this->migrator->add('halaman_depan.pendaftaran_diaktifkan', false);

        foreach (self::KOSONG as $isian) {
            $this->migrator->add("halaman_depan.{$isian}", null);
        }
    }

    public function down(): void
    {
        foreach (['pendaftaran_diaktifkan', ...self::KOSONG] as $isian) {
            $this->migrator->deleteIfExists("halaman_depan.{$isian}");
        }
    }
};
