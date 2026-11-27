<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A semester, rombel, subject and teacher may have any number of ended
 * assignments but at most one active one, so a teacher who stops and comes
 * back keeps the whole history. penanda_aktif is 1 while tanggal_selesai is
 * empty and NULL otherwise; the unique index on it replaces the old one on
 * the four columns.
 *
 * MariaDB DDL is not transactional: the data is checked first, and every
 * piece is done only when missing, so a run that stopped halfway can simply
 * be run again. The new index is made before the old one is dropped, so
 * the foreign key on semester_id always has an index to use.
 */
return new class extends Migration
{
    private const string LAMA = 'penugasan_mengajar_unik';

    private const string BARU = 'penugasan_mengajar_unik_aktif';

    public function up(): void
    {
        $kembar = DB::query()->fromSub(DB::table('penugasan_mengajar')
            ->select(['semester_id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id'])
            ->whereNull('tanggal_selesai')
            ->groupBy('semester_id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id')
            ->havingRaw('count(*) > 1'), 'kembar')->count();

        if ($kembar > 0) {
            throw new RuntimeException("{$kembar} penugasan aktif ganda; rapikan dulu sebelum migrate.");
        }

        if (! Schema::hasColumn('penugasan_mengajar', 'penanda_aktif')) {
            Schema::table('penugasan_mengajar', function (Blueprint $table): void {
                $table->boolean('penanda_aktif')->nullable()->virtualAs('if(tanggal_selesai is null, 1, null)')->after('catatan_selesai');
            });
        }

        if (! Schema::hasIndex('penugasan_mengajar', self::BARU, 'unique')) {
            Schema::table('penugasan_mengajar', function (Blueprint $table): void {
                $table->unique(['semester_id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id', 'penanda_aktif'], self::BARU);
            });
        }

        if (Schema::hasIndex('penugasan_mengajar', self::LAMA, 'unique')) {
            Schema::table('penugasan_mengajar', function (Blueprint $table): void {
                $table->dropUnique(self::LAMA);
            });
        }
    }

    /**
     * Only possible while no semester, rombel, subject and teacher has more
     * than one assignment.
     */
    public function down(): void
    {
        $kembar = DB::query()->fromSub(DB::table('penugasan_mengajar')
            ->select(['semester_id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id'])
            ->groupBy('semester_id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id')
            ->havingRaw('count(*) > 1'), 'kembar')->count();

        if ($kembar > 0) {
            throw new RuntimeException("{$kembar} penugasan punya riwayat berhenti dan kembali; migration ini tidak bisa dibatalkan.");
        }

        Schema::table('penugasan_mengajar', function (Blueprint $table): void {
            $table->unique(['semester_id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id'], self::LAMA);
        });

        Schema::table('penugasan_mengajar', function (Blueprint $table): void {
            $table->dropUnique(self::BARU);
            $table->dropColumn('penanda_aktif');
        });
    }
};
