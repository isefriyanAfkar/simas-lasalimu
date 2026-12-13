<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skorsing seorang siswa: rentang tanggal (kedua ujung termasuk) yang
 * dijatuhkan BK, paling sering atas dasar tindak lanjut tahap 80.
 * tahun_ajaran_id dan rombel_id disalin saat dijatuhkan. catatan adalah
 * teks bebas BK. Skorsing tidak pernah diubah atau dihapus, hanya dibatalkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skorsing_siswa', function (Blueprint $table) {
            $table->id();
            $table->foreignId('siswa_id')->constrained('siswa')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->foreignId('rombel_id')->constrained('rombel')->restrictOnDelete();
            $table->date('tanggal_mulai');
            $table->date('tanggal_selesai');
            $table->foreignId('tindak_lanjut_poin_id')->nullable()->constrained('tindak_lanjut_poin')->restrictOnDelete();
            $table->text('catatan')->nullable();
            $table->foreignId('dicatat_oleh')->constrained('users')->restrictOnDelete();
            $table->dateTime('dibatalkan_pada')->nullable();
            $table->foreignId('dibatalkan_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('alasan_batal')->nullable();
            $table->timestamps();

            $table->index(['siswa_id', 'tanggal_mulai', 'tanggal_selesai']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skorsing_siswa');
    }
};
