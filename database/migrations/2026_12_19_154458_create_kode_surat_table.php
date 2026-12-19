<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daftar kode klasifikasi surat (misalnya 421.3) yang dipakai pada nomor
 * surat keluar. Kode tidak boleh berisi garis miring karena ikut membentuk
 * nomor; kode yang sudah dipakai surat tidak dihapus, hanya dinonaktifkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kode_surat', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 20)->unique();
            $table->string('nama', 150);
            $table->boolean('aktif')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kode_surat');
    }
};
