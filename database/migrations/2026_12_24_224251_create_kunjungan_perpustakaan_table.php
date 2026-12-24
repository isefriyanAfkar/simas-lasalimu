<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Satu baris = satu kunjungan satu orang (siswa atau PTK, tepat satu) ke
 * perpustakaan. rombel_id dan tahun_ajaran_id disalin saat dicatat dan tidak
 * berubah saat siswa dipindah rombel. Baris tidak pernah dihapus: catatan
 * yang keliru ditandai batal (dibatalkan_pada) dan tidak dihitung. Hanya
 * KunjunganService yang menulis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kunjungan_perpustakaan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('siswa_id')->nullable()->constrained('siswa')->restrictOnDelete();
            $table->foreignId('ptk_id')->nullable()->constrained('ptk')->restrictOnDelete();
            $table->foreignId('rombel_id')->nullable()->constrained('rombel')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->string('tujuan', 30);
            $table->date('tanggal');
            $table->dateTime('waktu');
            $table->foreignId('dicatat_oleh')->constrained('users')->restrictOnDelete();
            $table->dateTime('dibatalkan_pada')->nullable();
            $table->foreignId('dibatalkan_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['tanggal', 'dibatalkan_pada']);
            $table->index(['siswa_id', 'waktu']);
            $table->index(['ptk_id', 'waktu']);
        });

        DB::statement('ALTER TABLE kunjungan_perpustakaan ADD CONSTRAINT kunjungan_tepat_satu_orang CHECK ((siswa_id IS NULL) <> (ptk_id IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('kunjungan_perpustakaan');
    }
};
