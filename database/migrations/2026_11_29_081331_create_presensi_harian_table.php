<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The daily attendance record: one row per person (a student or a staff
 * member, CHECK) per date, unique. The rows are the lock two scans of the
 * same person meet on. rombel_id is the student's rombel on that day, taken
 * from RombelSiswa when the row is made, so reports of past days do not
 * change when a student moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('presensi_harian', function (Blueprint $table) {
            $table->id();
            $table->string('kelompok', 10);
            $table->foreignId('siswa_id')->nullable()->constrained('siswa')->restrictOnDelete();
            $table->foreignId('ptk_id')->nullable()->constrained('ptk')->restrictOnDelete();
            $table->date('tanggal');
            $table->string('status', 10);
            $table->time('jam_masuk')->nullable();
            $table->time('jam_pulang')->nullable();
            $table->unsignedSmallInteger('menit_terlambat')->nullable();
            $table->string('sumber', 10);
            $table->string('keterangan', 500)->nullable();
            $table->foreignId('rombel_id')->nullable()->constrained('rombel')->restrictOnDelete();
            $table->foreignId('dicatat_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('diubah_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['siswa_id', 'tanggal']);
            $table->unique(['ptk_id', 'tanggal']);
            $table->index(['tanggal', 'kelompok']);
            $table->index(['rombel_id', 'tanggal']);
        });

        DB::statement('alter table `presensi_harian` add constraint `presensi_harian_satu_orang` check ((`siswa_id` is null) <> (`ptk_id` is null))');
    }

    public function down(): void
    {
        Schema::dropIfExists('presensi_harian');
    }
};
