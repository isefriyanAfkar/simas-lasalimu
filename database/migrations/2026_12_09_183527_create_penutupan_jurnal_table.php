<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tanggal jurnal mengajar yang sudah ditutup: satu baris per tanggal, unik,
 * ditulis PenutupanJurnalService dalam transaksi yang sama dengan jam tidak
 * terisi serta alpa dan bolos yang ditetapkannya. Tanggal tanpa pelajaran
 * ikut dicatat, sehingga jadwal yang berubah sesudahnya tidak menutup
 * tanggal itu lagi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('penutupan_jurnal', function (Blueprint $table) {
            $table->id();
            $table->date('tanggal')->unique();
            $table->boolean('ada_pelajaran');
            $table->unsignedInteger('jumlah_tidak_terisi')->default(0);
            $table->unsignedInteger('jumlah_alpa')->default(0);
            $table->unsignedInteger('jumlah_bolos')->default(0);
            $table->dateTime('ditutup_pada');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('penutupan_jurnal');
    }
};
