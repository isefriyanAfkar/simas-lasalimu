<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daftar buku per judul (bukan per eksemplar). jumlah_total adalah hasil
 * hitung fisik petugas dan hanya berubah lewat "Catat ulang total":
 * setiap pencatatan menaikkan revisi_total dan mengisi total_dicatat_pada.
 * Stok tersedia tidak disimpan, dihitung dari total, pinjaman berstatus
 * Dipinjam, dan pinjaman Hilang yang dinyatakan pada revisi total yang
 * sedang berlaku (lihat StokBuku). mata_pelajaran dipakai restrictOnDelete;
 * buku yang sudah punya pinjaman tidak dihapus, hanya dinonaktifkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buku', function (Blueprint $table) {
            $table->id();
            $table->string('judul', 255);
            $table->string('pengarang', 150)->nullable();
            $table->string('penerbit', 150)->nullable();
            $table->unsignedSmallInteger('tahun_terbit')->nullable();
            $table->string('jenis', 20);
            $table->foreignId('mata_pelajaran_id')->nullable()->constrained('mata_pelajaran')->restrictOnDelete();
            $table->unsignedTinyInteger('tingkat')->nullable();
            $table->unsignedInteger('jumlah_total')->default(0);
            $table->unsignedInteger('revisi_total')->default(0);
            $table->dateTime('total_dicatat_pada');
            $table->boolean('aktif')->default(true);
            $table->text('keterangan')->nullable();
            $table->timestamps();

            $table->index('jenis');
            $table->index('tingkat');
            $table->index(['aktif', 'judul']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('buku');
    }
};
