<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Satu baris per pinjam massal (satu judul untuk satu rombel pada satu
 * hari). Hanya penanda kelompok: pinjaman, pengecualian, dan tanggungan
 * tetap per siswa di tabel pinjaman, dengan rombel dan tahun ajaran saat
 * dipinjam. Hanya PeminjamanService yang menulis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kelompok_pinjaman', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buku_id')->constrained('buku')->restrictOnDelete();
            $table->foreignId('rombel_id')->constrained('rombel')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->date('tanggal_pinjam');
            $table->date('jatuh_tempo');
            $table->foreignId('dicatat_oleh')->constrained('users')->restrictOnDelete();
            $table->string('keterangan', 500)->nullable();
            $table->timestamps();

            $table->index(['buku_id', 'rombel_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kelompok_pinjaman');
    }
};
