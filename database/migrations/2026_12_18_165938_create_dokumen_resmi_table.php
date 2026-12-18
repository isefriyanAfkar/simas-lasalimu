<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dokumen resmi yang menunggu atau sudah mendapat persetujuan kepala
 * sekolah (roster semester, surat tindak lanjut, dan jenis lain kelak).
 * jenis menentukan tabel sumber_id dan golongan cetakan, sehingga sumber_id
 * tidak punya foreign key. isian adalah masukan penyusun (teks dan angka
 * saja). Hanya DokumenResmiService yang menulis tabel ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dokumen_resmi', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 40);
            $table->unsignedBigInteger('sumber_id');
            $table->string('status', 15);
            $table->json('isian')->nullable();
            $table->foreignId('penyusun_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('diajukan_pada')->nullable();
            $table->foreignId('ditolak_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('ditolak_pada')->nullable();
            $table->text('catatan_tolak')->nullable();
            $table->timestamps();

            $table->index(['jenis', 'sumber_id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dokumen_resmi');
    }
};
