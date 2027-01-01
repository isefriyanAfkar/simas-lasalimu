<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permohonan tidak hadir dan rinciannya per tanggal. Satu tabel untuk siswa
 * dan guru: tepat satu dari siswa_id atau ptk_id (CHECK). penanda_aktif bernilai
 * 1 selama hari masih menunggu, diterapkan, atau gagal, sehingga indeks unik
 * menjaga satu permohonan aktif per siswa per tanggal, juga terhadap dua
 * kiriman bersamaan. Hanya PermohonanPresensiService yang menulis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permohonan_presensi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('siswa_id')->nullable()->constrained('siswa')->restrictOnDelete();
            $table->foreignId('ptk_id')->nullable()->constrained('ptk')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->foreignId('rombel_id')->nullable()->constrained('rombel')->restrictOnDelete();
            $table->string('jenis', 10);
            $table->date('tanggal_mulai');
            $table->date('tanggal_selesai');
            $table->string('alasan', 500);
            $table->string('bukti_path')->nullable();
            $table->foreignId('diajukan_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->string('pemeriksaan', 20)->default('belum_diperiksa');
            $table->foreignId('diperiksa_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('diperiksa_pada')->nullable();
            $table->string('alasan_penolakan', 500)->nullable();
            $table->foreignId('dibatalkan_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('dibatalkan_pada')->nullable();
            $table->timestamps();

            $table->index(['pemeriksaan', 'created_at']);
        });

        DB::statement('alter table `permohonan_presensi` add constraint `permohonan_presensi_satu_orang` check ((`siswa_id` is null) <> (`ptk_id` is null))');

        Schema::create('permohonan_presensi_hari', function (Blueprint $table) {
            $table->id();
            $table->foreignId('permohonan_presensi_id')->constrained('permohonan_presensi')->restrictOnDelete();
            $table->foreignId('siswa_id')->nullable()->constrained('siswa')->restrictOnDelete();
            $table->foreignId('ptk_id')->nullable()->constrained('ptk')->restrictOnDelete();
            $table->date('tanggal');
            $table->string('status', 12)->default('menunggu');
            $table->string('alasan_lewat', 255)->nullable();
            $table->string('keadaan_awal', 10)->nullable();
            $table->foreignId('presensi_harian_id')->nullable()->constrained('presensi_harian')->nullOnDelete();
            $table->dateTime('diterapkan_pada')->nullable();
            $table->dateTime('dibatalkan_pada')->nullable();
            $table->boolean('ditolak')->default(false);
            $table->boolean('penanda_aktif')->nullable()->virtualAs("if(status in ('menunggu', 'diterapkan', 'gagal'), 1, null)");
            $table->timestamps();

            $table->unique(['siswa_id', 'tanggal', 'penanda_aktif']);
            $table->index(['status', 'tanggal']);
        });

        DB::statement('alter table `permohonan_presensi_hari` add constraint `permohonan_presensi_hari_satu_orang` check ((`siswa_id` is null) <> (`ptk_id` is null))');
    }

    public function down(): void
    {
        Schema::dropIfExists('permohonan_presensi_hari');
        Schema::dropIfExists('permohonan_presensi');
    }
};
