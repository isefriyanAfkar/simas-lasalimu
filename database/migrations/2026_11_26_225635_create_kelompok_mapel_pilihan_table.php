<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Groups of students who chose a subject of kind pilihan ("BIO 1"), per
     * semester and tingkat, each with one teacher, planned JP and an optional
     * capacity; formed again every semester.
     *
     * anggota_kelompok_mapel_pilihan copies the group's semester and subject,
     * guarded by a foreign key on (kelompok_id, semester_id,
     * mata_pelajaran_id), so the unique index on (semester_id,
     * mata_pelajaran_id, siswa_id) keeps a student in at most one group per
     * subject per semester. A member who leaves school stays as history.
     */
    public function up(): void
    {
        Schema::create('kelompok_mapel_pilihan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('semester_id')->constrained('semester')->restrictOnDelete();
            $table->unsignedTinyInteger('tingkat');
            $table->foreignId('mata_pelajaran_id')->constrained('mata_pelajaran')->restrictOnDelete();
            $table->string('nama', 30);
            $table->foreignId('ptk_id')->constrained('ptk')->restrictOnDelete();
            $table->unsignedTinyInteger('jp');
            $table->unsignedTinyInteger('kapasitas')->nullable();
            $table->timestamps();

            $table->unique(['semester_id', 'mata_pelajaran_id', 'nama'], 'kelompok_mapel_pilihan_unik');
            $table->unique(['id', 'semester_id', 'mata_pelajaran_id'], 'kelompok_mapel_pilihan_kunci_anggota');
        });

        Schema::create('anggota_kelompok_mapel_pilihan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kelompok_id')->constrained('kelompok_mapel_pilihan', indexName: 'anggota_kelompok_kelompok_id_foreign')->restrictOnDelete();
            $table->foreignId('semester_id')->constrained('semester', indexName: 'anggota_kelompok_semester_id_foreign')->restrictOnDelete();
            $table->foreignId('mata_pelajaran_id')->constrained('mata_pelajaran', indexName: 'anggota_kelompok_mata_pelajaran_id_foreign')->restrictOnDelete();
            $table->foreignId('siswa_id')->constrained('siswa', indexName: 'anggota_kelompok_siswa_id_foreign')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['semester_id', 'mata_pelajaran_id', 'siswa_id'], 'anggota_kelompok_satu_per_mapel');
            $table->foreign(['kelompok_id', 'semester_id', 'mata_pelajaran_id'], 'anggota_kelompok_kelompok_foreign')
                ->references(['id', 'semester_id', 'mata_pelajaran_id'])
                ->on('kelompok_mapel_pilihan')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('anggota_kelompok_mapel_pilihan');
        Schema::dropIfExists('kelompok_mapel_pilihan');
    }
};
