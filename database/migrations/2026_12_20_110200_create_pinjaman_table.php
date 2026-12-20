<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Satu baris = satu eksemplar untuk satu peminjam (siswa atau PTK, tepat
 * satu). rombel_id dan tahun_ajaran_id disalin saat dipinjam dan tidak
 * berubah saat siswa dipindah rombel. Baris tidak pernah dihapus.
 * revisi_total_saat_hilang menyalin buku.revisi_total saat dinyatakan
 * hilang: hanya hilang pada revisi yang sedang berlaku yang mengurangi
 * stok tersedia. Hanya PeminjamanService dan PengembalianService yang
 * menulis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pinjaman', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buku_id')->constrained('buku')->restrictOnDelete();
            $table->string('jenis', 20);
            $table->foreignId('siswa_id')->nullable()->constrained('siswa')->restrictOnDelete();
            $table->foreignId('ptk_id')->nullable()->constrained('ptk')->restrictOnDelete();
            $table->foreignId('rombel_id')->nullable()->constrained('rombel')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->foreignId('kelompok_pinjaman_id')->nullable()->constrained('kelompok_pinjaman')->restrictOnDelete();
            $table->date('tanggal_pinjam');
            $table->date('jatuh_tempo');
            $table->string('status', 20)->default('dipinjam');
            $table->date('tanggal_kembali')->nullable();
            $table->string('kondisi_kembali', 10)->nullable();
            $table->dateTime('dinyatakan_hilang_pada')->nullable();
            $table->unsignedInteger('revisi_total_saat_hilang')->nullable();
            $table->foreignId('dicatat_oleh')->constrained('users')->restrictOnDelete();
            $table->foreignId('ditutup_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('catatan', 500)->nullable();
            $table->timestamps();

            $table->unique(['kelompok_pinjaman_id', 'siswa_id']);
            $table->index(['buku_id', 'status']);
            $table->index(['siswa_id', 'status']);
            $table->index(['ptk_id', 'status']);
            $table->index(['rombel_id', 'status']);
            $table->index(['status', 'jatuh_tempo']);
        });

        DB::statement('ALTER TABLE pinjaman ADD CONSTRAINT pinjaman_tepat_satu_peminjam CHECK ((siswa_id IS NULL) <> (ptk_id IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('pinjaman');
    }
};
