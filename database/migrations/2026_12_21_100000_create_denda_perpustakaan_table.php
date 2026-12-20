<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tagihan denda per pinjaman (terlambat, hilang, rusak), satu per jenis per
 * pinjaman. nominal dan jumlah_hari disalin saat tagihan dibuat, sehingga
 * perubahan pengaturan tidak mengubah tagihan lama. Tanpa pembukuan kas.
 * Hanya DendaService yang menulis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('denda_perpustakaan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pinjaman_id')->constrained('pinjaman')->restrictOnDelete();
            $table->string('jenis', 20);
            $table->unsignedSmallInteger('jumlah_hari')->nullable();
            $table->unsignedInteger('nominal');
            $table->string('status', 20)->default('belum_dibayar');
            $table->string('alasan_dibebaskan', 500)->nullable();
            $table->dateTime('diselesaikan_pada')->nullable();
            $table->foreignId('diselesaikan_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('dibuat_oleh')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['pinjaman_id', 'jenis']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('denda_perpustakaan');
    }
};
