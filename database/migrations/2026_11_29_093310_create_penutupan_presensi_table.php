<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The days already closed, per group: one row per date and group, unique,
 * written by PenutupanPresensiService in the same transaction as the
 * absences it records. A day without school is recorded too, so a holiday
 * deleted afterwards never turns into absences for days that are past.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('penutupan_presensi', function (Blueprint $table) {
            $table->id();
            $table->date('tanggal');
            $table->string('kelompok', 10);
            $table->boolean('hari_sekolah');
            $table->unsignedInteger('jumlah_alpa')->default(0);
            $table->unsignedInteger('jumlah_tanpa_pulang')->default(0);
            $table->dateTime('ditutup_pada');
            $table->timestamps();

            $table->unique(['tanggal', 'kelompok']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('penutupan_presensi');
    }
};
