<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The weekly attendance times become dated versions: a change is a new row
 * of the same group and day of the week, in force from berlaku_mulai. The
 * 14 rows written by create_waktu_presensi keep berlaku_mulai null: they hold
 * from the start. JadwalPresensi::untuk takes, for a date, the latest version
 * whose berlaku_mulai is on or before it.
 *
 * One version per group, day of the week and start date, the first one
 * included: berlaku_kunci (generated) stands for null as 1000-01-01, so the
 * unique index also covers it. No column is dropped; only the old unique
 * index on (kelompok, hari) is replaced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waktu_presensi', function (Blueprint $table) {
            $table->date('berlaku_mulai')->nullable()->after('hari');
            $table->date('berlaku_kunci')->virtualAs("coalesce(berlaku_mulai, '1000-01-01')")->after('berlaku_mulai');
        });

        Schema::table('waktu_presensi', function (Blueprint $table) {
            $table->unique(['kelompok', 'hari', 'berlaku_kunci'], 'waktu_presensi_kelompok_hari_berlaku_unique');
            $table->dropUnique(['kelompok', 'hari']);
        });
    }

    /**
     * Going back keeps only the first version of each group and day, as the
     * old unique index allows; later versions are removed.
     */
    public function down(): void
    {
        DB::table('waktu_presensi')->whereNotNull('berlaku_mulai')->delete();

        Schema::table('waktu_presensi', function (Blueprint $table) {
            $table->unique(['kelompok', 'hari']);
            $table->dropUnique('waktu_presensi_kelompok_hari_berlaku_unique');
            $table->dropColumn(['berlaku_kunci', 'berlaku_mulai']);
        });
    }
};
