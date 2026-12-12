<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan poin seorang siswa (pelanggaran atau prestasi, otomatis atau
 * manual). rombel_id, tahun_ajaran_id, semester_id, poin, dan rahasia
 * disalin saat dicatat, sehingga catatan lama tidak berubah kalau siswa
 * pindah rombel atau bobot aturan diubah. poin bertipe smallint karena
 * saldo awal dari aplikasi lama bisa lebih dari 255. Catatan tidak pernah
 * dihapus, hanya dibatalkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catatan_poin', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 15);
            $table->foreignId('siswa_id')->constrained('siswa')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->foreignId('semester_id')->constrained('semester')->restrictOnDelete();
            $table->foreignId('rombel_id')->constrained('rombel')->restrictOnDelete();
            $table->foreignId('aturan_poin_id')->constrained('aturan_poin')->restrictOnDelete();
            $table->date('tanggal');
            $table->unsignedSmallInteger('poin');
            $table->boolean('rahasia')->default(false);
            $table->string('sumber', 15);
            $table->string('pemicu', 15)->nullable();
            $table->unsignedTinyInteger('jumlah_blok')->nullable();
            $table->text('keterangan')->nullable();
            $table->foreignId('dicatat_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('dibatalkan_pada')->nullable();
            $table->foreignId('dibatalkan_oleh')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('alasan_batal')->nullable();
            $table->boolean('penanda_aktif')->nullable()->virtualAs('if(dibatalkan_pada is null, 1, null)');
            $table->timestamps();

            $table->unique(['siswa_id', 'tanggal', 'pemicu', 'penanda_aktif'], 'catatan_poin_siswa_tanggal_pemicu_aktif_unique');
            $table->index(['tahun_ajaran_id', 'siswa_id']);
            $table->index(['rombel_id', 'tanggal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catatan_poin');
    }
};
