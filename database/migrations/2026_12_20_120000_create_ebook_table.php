<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daftar tautan e-book (bukan berkas). Tidak dirujuk data lain, jadi boleh
 * dihapus permanen; mata_pelajaran dipakai restrictOnDelete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ebook', function (Blueprint $table) {
            $table->id();
            $table->string('judul', 255);
            $table->string('url', 2048);
            $table->foreignId('mata_pelajaran_id')->nullable()->constrained('mata_pelajaran')->restrictOnDelete();
            $table->unsignedTinyInteger('tingkat')->nullable();
            $table->boolean('aktif')->default(true);
            $table->timestamps();

            $table->index(['aktif', 'judul']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ebook');
    }
};
