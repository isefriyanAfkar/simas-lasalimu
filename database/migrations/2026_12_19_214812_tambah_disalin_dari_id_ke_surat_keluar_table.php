<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Asal salinan surat keluar: disalin_dari_id menunjuk baris surat_keluar
 * yang ditolak atau dicabut dan disalin ke draf baru oleh
 * SuratKeluarService::salinKeDraf. Kosong untuk surat yang disusun biasa.
 * Aturan "satu salinan Draf per surat" dibaca dari kolom ini, bukan dari log
 * aktivitas. restrictOnDelete, sama dengan FK lain di tabel ini (baris surat
 * keluar tidak pernah dihapus). Indeks dibuat oleh foreignId.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surat_keluar', function (Blueprint $table) {
            $table->foreignId('disalin_dari_id')->nullable()->after('dokumen_resmi_id')
                ->constrained('surat_keluar')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('surat_keluar', function (Blueprint $table) {
            $table->dropConstrainedForeignId('disalin_dari_id');
        });
    }
};
