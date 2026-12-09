<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buka kunci jurnal: dibuka_sampai diisi operator lewat
 * JurnalMengajarService::bukaKunci; selama belum lewat, guru blok itu masih
 * bisa mengubah jurnal tanggal yang sudah lewat. Indeks (status, tanggal)
 * untuk layar Jurnal Mengajar, yang menyaring status (bawaannya tidak
 * terisi).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pertemuan_kelas', function (Blueprint $table) {
            $table->dateTime('dibuka_sampai')->nullable()->after('penggantian_guru_id');

            $table->index('dibuka_sampai');
            $table->index(['status', 'tanggal']);
        });
    }

    public function down(): void
    {
        Schema::table('pertemuan_kelas', function (Blueprint $table) {
            $table->dropIndex(['status', 'tanggal']);
            $table->dropIndex(['dibuka_sampai']);
            $table->dropColumn('dibuka_sampai');
        });
    }
};
