<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which teacher teaches which subject in which rombel, per semester, with
     * the planned hours per week (jp). tahun_ajaran_id is a copy guarded by
     * two foreign keys, (rombel_id, tahun_ajaran_id) and (semester_id,
     * tahun_ajaran_id): the database refuses a rombel from another school
     * year than the semester's. A semester, rombel, subject and teacher pair
     * appears at most once. An assignment that ends keeps its row, with
     * tanggal_selesai and catatan_selesai; a replacement is a new row.
     */
    public function up(): void
    {
        Schema::create('penugasan_mengajar', function (Blueprint $table) {
            $table->id();
            $table->foreignId('semester_id')->constrained('semester')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->foreignId('rombel_id')->constrained('rombel')->restrictOnDelete();
            $table->foreignId('mata_pelajaran_id')->constrained('mata_pelajaran')->restrictOnDelete();
            $table->foreignId('ptk_id')->constrained('ptk')->restrictOnDelete();
            $table->unsignedTinyInteger('jp');
            $table->date('tanggal_selesai')->nullable();
            $table->string('catatan_selesai', 500)->nullable();
            $table->timestamps();

            $table->unique(['semester_id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id'], 'penugasan_mengajar_unik');
            $table->foreign(['rombel_id', 'tahun_ajaran_id'], 'penugasan_mengajar_rombel_tahun_ajaran_foreign')
                ->references(['id', 'tahun_ajaran_id'])
                ->on('rombel')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign(['semester_id', 'tahun_ajaran_id'], 'penugasan_mengajar_semester_tahun_ajaran_foreign')
                ->references(['id', 'tahun_ajaran_id'])
                ->on('semester')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('penugasan_mengajar');
    }
};
