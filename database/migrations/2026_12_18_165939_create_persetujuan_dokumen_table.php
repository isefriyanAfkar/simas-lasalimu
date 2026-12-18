<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persetujuan kepala sekolah atas sebuah dokumen resmi: salinan JSON
 * kanonik isi dokumen beserta sidik sha256-nya, penanda tangan yang
 * disalin saat itu, dan kode verifikasi acak untuk QR. Satu dokumen bisa
 * punya beberapa persetujuan sepanjang riwayatnya, tetapi paling banyak
 * satu yang sah (dijaga DokumenResmiService).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('persetujuan_dokumen', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dokumen_resmi_id')->constrained('dokumen_resmi')->restrictOnDelete();
            $table->char('kode_verifikasi', 32)->unique();
            $table->longText('salinan');
            $table->char('sidik', 64);
            $table->foreignId('penanda_tangan_ptk_id')->constrained('ptk')->restrictOnDelete();
            $table->string('penanda_tangan_nama');
            $table->string('penanda_tangan_nip')->nullable();
            $table->string('penanda_tangan_jabatan');
            $table->foreignId('disetujui_oleh')->constrained('users')->restrictOnDelete();
            $table->dateTime('disetujui_pada');
            $table->string('status', 15);
            $table->foreignId('dicabut_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('dicabut_pada')->nullable();
            $table->text('alasan_cabut')->nullable();
            $table->dateTime('gugur_pada')->nullable();
            $table->timestamps();

            $table->index(['dokumen_resmi_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('persetujuan_dokumen');
    }
};
