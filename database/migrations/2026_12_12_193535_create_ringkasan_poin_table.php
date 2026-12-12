<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Total poin seorang siswa dalam satu tahun ajaran dan tahap tata tertib
 * yang berlaku (null kalau belum mencapai tahap pertama). Turunan dari
 * catatan_poin yang dihitung ulang oleh Service.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ringkasan_poin', function (Blueprint $table) {
            $table->id();
            $table->foreignId('siswa_id')->constrained('siswa')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->unsignedInteger('total_pelanggaran')->default(0);
            $table->unsignedInteger('total_prestasi')->default(0);
            $table->unsignedTinyInteger('tahap')->nullable();
            $table->timestamps();

            $table->unique(['siswa_id', 'tahun_ajaran_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ringkasan_poin');
    }
};
