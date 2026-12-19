<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Register surat masuk: bukan dokumen resmi (tanpa persetujuan, QR, atau
 * disposisi). (tahun, urut) adalah nomor agenda, diberikan SuratMasukService
 * lewat PenghitungNomorSurat jenis 'masuk', tidak pernah berubah dan tidak
 * dipakai ulang; indeks unik adalah penjaga terakhir. Tidak ada hapus: salah
 * catat ditandai batal dengan alasan. pindaian adalah path di disk privat
 * (folder pindaian-surat-masuk/{tahun}), tidak pernah URL. Hanya
 * SuratMasukService yang menulis tabel ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('surat_masuk', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedInteger('urut');
            $table->date('tanggal_terima');
            $table->string('nomor_surat', 100);
            $table->date('tanggal_surat');
            $table->string('instansi_pengirim', 200);
            $table->string('hal', 255);
            $table->string('sifat', 10);
            $table->string('pengantar_nama', 100)->nullable();
            $table->string('pengantar_hp', 20)->nullable();
            $table->string('nomor_paket', 60)->nullable();
            $table->string('penerima_nama', 100)->nullable();
            $table->string('pindaian', 255)->nullable();
            $table->foreignId('dicatat_oleh')->constrained('users')->restrictOnDelete();
            $table->timestamp('dibatalkan_pada')->nullable();
            $table->foreignId('dibatalkan_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('alasan_batal')->nullable();
            $table->timestamps();

            $table->unique(['tahun', 'urut']);
            $table->index('tanggal_terima');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('surat_masuk');
    }
};
