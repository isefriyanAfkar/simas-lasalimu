<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Register surat keluar: satu baris per surat, sekaligus sumber_id dokumen
 * resmi jenis 'surat-keluar-umum'. kode_surat_id, hal, alamat_penerima, dan
 * sifat adalah salinan isian dokumen untuk register. tahun, urut, nomor, dan
 * tanggal_nomor kosong sampai surat diajukan, lalu tidak pernah berubah dan
 * tidak dipakai ulang (juga bila surat ditolak). Indeks unik (tahun, urut)
 * adalah penjaga terakhir nomor ganda. Hanya SuratKeluarService dan
 * JenisDokumenSuratKeluar::beriNomor yang menulis tabel ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('surat_keluar', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kode_surat_id')->constrained('kode_surat')->restrictOnDelete();
            $table->string('hal', 255);
            $table->text('alamat_penerima');
            $table->string('sifat', 10);
            $table->foreignId('dokumen_resmi_id')->nullable()->unique()->constrained('dokumen_resmi')->restrictOnDelete();
            $table->unsignedSmallInteger('tahun')->nullable();
            $table->unsignedInteger('urut')->nullable();
            $table->string('nomor', 60)->nullable()->unique();
            $table->date('tanggal_nomor')->nullable();
            $table->foreignId('dibuat_oleh')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tahun', 'urut']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('surat_keluar');
    }
};
