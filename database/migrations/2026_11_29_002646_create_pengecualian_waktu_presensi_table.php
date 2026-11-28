<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Other times for one group on one date (for example leaving early because
 * of a meeting). At most one per date and group. An exception also makes a
 * day a school day that the week does not, such as a replacement Saturday.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pengecualian_waktu_presensi', function (Blueprint $table) {
            $table->id();
            $table->date('tanggal');
            $table->string('kelompok', 10);
            $table->time('mulai_masuk');
            $table->time('batas_masuk');
            $table->time('mulai_pulang');
            $table->time('batas_pulang');
            $table->string('keterangan', 255);
            $table->timestamps();

            $table->unique(['tanggal', 'kelompok']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pengecualian_waktu_presensi');
    }
};
