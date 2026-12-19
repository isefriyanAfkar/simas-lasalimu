<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penghitung nomor surat: satu baris per jenis ('keluar'; kelak 'masuk') per
 * tahun kalender. terakhir adalah nomor urut terakhir yang diberikan. Baris
 * dipastikan ada dengan insertOrIgnore di luar transaksi, lalu dikunci lewat
 * primary key saat nomor diberikan. Hanya PenghitungNomorSurat yang menulis
 * tabel ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('penghitung_nomor_surat', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 10);
            $table->unsignedSmallInteger('tahun');
            $table->unsignedInteger('terakhir')->default(0);
            $table->timestamps();

            $table->unique(['jenis', 'tahun']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('penghitung_nomor_surat');
    }
};
