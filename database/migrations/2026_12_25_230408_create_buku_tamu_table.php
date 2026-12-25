<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Buku tamu: kiriman tamu dari formulir publik, dan baris kunci per sidik
     * isian untuk menolak kiriman ganda yang datang bersamaan.
     */
    public function up(): void
    {
        Schema::create('buku_tamu', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 30);
            $table->string('golongan', 10);
            $table->string('nama', 100);
            $table->string('asal', 150)->nullable();
            $table->string('nama_siswa', 100)->nullable();
            $table->string('kelas', 20)->nullable();
            $table->string('keperluan', 500);
            $table->string('nomor_hp', 20)->nullable();
            $table->text('saran')->nullable();
            $table->unsignedSmallInteger('jumlah_orang')->default(1);
            $table->text('nama_anggota')->nullable();
            $table->date('tanggal');
            $table->dateTime('waktu');
            $table->dateTime('ditandai_sampah_pada')->nullable();
            $table->foreignId('ditandai_sampah_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['tanggal', 'golongan']);
        });

        Schema::create('kunci_kiriman_tamu', function (Blueprint $table) {
            $table->char('sidik', 64)->primary();
            $table->dateTime('waktu_terakhir')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kunci_kiriman_tamu');
        Schema::dropIfExists('buku_tamu');
    }
};
