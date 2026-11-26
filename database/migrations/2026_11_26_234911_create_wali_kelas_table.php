<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The homeroom teacher of a rombel, with its history: a row is active
     * while tanggal_selesai is empty. tahun_ajaran_id is a copy of the
     * rombel's school year, guarded by a foreign key on (rombel_id,
     * tahun_ajaran_id).
     *
     * Second layer for "at most one" (WaliKelasService checks first under
     * locks): penanda_aktif is 1 while active and NULL otherwise, so the
     * unique index on (rombel_id, penanda_aktif) allows one active row per
     * rombel, and the one on (ptk_id, tahun_ajaran_id, penanda_aktif) one
     * active rombel per teacher per school year.
     */
    public function up(): void
    {
        Schema::create('wali_kelas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rombel_id')->constrained('rombel')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->foreignId('ptk_id')->constrained('ptk')->restrictOnDelete();
            $table->date('tanggal_mulai');
            $table->date('tanggal_selesai')->nullable();
            $table->string('catatan', 500)->nullable();
            $table->boolean('penanda_aktif')->nullable()->virtualAs('if(tanggal_selesai is null, 1, null)');
            $table->timestamps();

            $table->unique(['rombel_id', 'penanda_aktif'], 'wali_kelas_satu_per_rombel');
            $table->unique(['ptk_id', 'tahun_ajaran_id', 'penanda_aktif'], 'wali_kelas_satu_rombel_per_guru');
            $table->foreign(['rombel_id', 'tahun_ajaran_id'], 'wali_kelas_rombel_tahun_ajaran_foreign')
                ->references(['id', 'tahun_ajaran_id'])
                ->on('rombel')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wali_kelas');
    }
};
