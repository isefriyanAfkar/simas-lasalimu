<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sub-bab tata tertib (I.A KEPRIBADIAN, dan seterusnya) serta kelompok
 * Prestasi dan Saldo awal. bab berisi string kosong, bukan NULL, untuk
 * kategori tanpa bab: MariaDB menganggap tiap NULL berbeda, jadi indeks unik
 * (jenis, bab, kode) tidak akan menjaga kategori tanpa bab kalau babnya NULL.
 * rahasia berarti butir di dalamnya hanya terlihat oleh BK dan kepala sekolah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kategori_poin', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 15);
            $table->string('bab', 3)->default('');
            $table->string('kode', 10);
            $table->string('nama', 100);
            $table->boolean('rahasia')->default(false);
            $table->unsignedSmallInteger('urutan');
            $table->timestamps();

            $table->unique(['jenis', 'bab', 'kode']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kategori_poin');
    }
};
