<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Butir tata tertib dengan bobot poinnya, dan butir prestasi. Butir yang tidak
 * dipakai lagi dinonaktifkan (dinonaktifkan_pada), tidak dihapus, karena
 * dirujuk catatan poin. pemicu_otomatis mengikat butir pada satu kejadian
 * presensi; NULL boleh banyak, jadi hanya butir berpemicu yang dijaga unik.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aturan_poin', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kategori_poin_id')->constrained('kategori_poin')->restrictOnDelete();
            $table->string('kode', 20)->unique();
            $table->text('uraian');
            $table->unsignedTinyInteger('poin');
            $table->string('pemicu_otomatis', 15)->nullable()->unique();
            $table->unsignedSmallInteger('urutan');
            $table->dateTime('dinonaktifkan_pada')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aturan_poin');
    }
};
