<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kehadiran siswa di satu pertemuan: satu baris per peserta (yang hadir
 * juga), unik per pertemuan dan siswa. rombel_id adalah rombel siswa saat
 * jurnal disimpan, sehingga rekap pertemuan lama tidak berubah kalau siswa
 * pindah rombel. penanda adalah tanda otomatis yang dilihat guru saat
 * menyimpan (sakit atau izin di presensi harian, belum masuk gerbang).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kehadiran_kelas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pertemuan_kelas_id')->constrained('pertemuan_kelas')->restrictOnDelete();
            $table->foreignId('siswa_id')->constrained('siswa')->restrictOnDelete();
            $table->foreignId('rombel_id')->constrained('rombel')->restrictOnDelete();
            $table->string('status', 15);
            $table->string('penanda', 15)->nullable();
            $table->timestamps();

            $table->unique(['pertemuan_kelas_id', 'siswa_id']);
            $table->index(['rombel_id', 'status']);
            $table->index('siswa_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kehadiran_kelas');
    }
};
