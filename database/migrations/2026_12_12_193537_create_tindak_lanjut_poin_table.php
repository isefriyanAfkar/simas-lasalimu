<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tindak lanjut BK atas satu tahap tata tertib yang dicapai seorang siswa
 * dalam satu tahun ajaran. total_saat_tercapai adalah total poin ketika
 * tahap tercapai.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tindak_lanjut_poin', function (Blueprint $table) {
            $table->id();
            $table->foreignId('siswa_id')->constrained('siswa')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->unsignedTinyInteger('tahap');
            $table->unsignedInteger('total_saat_tercapai');
            $table->dateTime('tercapai_pada');
            $table->string('status', 15)->default('menunggu');
            $table->date('tanggal_tindakan')->nullable();
            $table->foreignId('ditangani_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('hasil')->nullable();
            $table->text('catatan')->nullable();
            $table->string('nomor_surat', 100)->nullable();
            $table->timestamps();

            $table->unique(['siswa_id', 'tahun_ajaran_id', 'tahap']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tindak_lanjut_poin');
    }
};
