<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The weekly attendance times: one row per group (siswa, ptk) and day of the
 * week (1 = Monday ... 7 = Sunday), written here once and afterwards only
 * changed through WaktuPresensiService. Monday to Friday start as school days
 * (06:00 opens arrival, 07:15 is the arrival limit, 14:00 opens leaving,
 * 17:00 closes the day); Saturday and Sunday are not school days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waktu_presensi', function (Blueprint $table) {
            $table->id();
            $table->string('kelompok', 10);
            $table->unsignedTinyInteger('hari');
            $table->boolean('hari_sekolah');
            $table->time('mulai_masuk')->nullable();
            $table->time('batas_masuk')->nullable();
            $table->time('mulai_pulang')->nullable();
            $table->time('batas_pulang')->nullable();
            $table->timestamps();

            $table->unique(['kelompok', 'hari']);
        });

        $sekarang = now();
        $baris = [];

        foreach (['siswa', 'ptk'] as $kelompok) {
            foreach (range(1, 7) as $hari) {
                $hariSekolah = $hari <= 5;
                $baris[] = [
                    'kelompok' => $kelompok,
                    'hari' => $hari,
                    'hari_sekolah' => $hariSekolah,
                    'mulai_masuk' => $hariSekolah ? '06:00:00' : null,
                    'batas_masuk' => $hariSekolah ? '07:15:00' : null,
                    'mulai_pulang' => $hariSekolah ? '14:00:00' : null,
                    'batas_pulang' => $hariSekolah ? '17:00:00' : null,
                    'created_at' => $sekarang,
                    'updated_at' => $sekarang,
                ];
            }
        }

        DB::table('waktu_presensi')->insert($baris);
    }

    public function down(): void
    {
        Schema::dropIfExists('waktu_presensi');
    }
};
