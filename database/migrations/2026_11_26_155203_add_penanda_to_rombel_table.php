<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A rombel is now named by tingkat and penanda, 1 to 3 capital letters or
 * digits (X-A, XI-C, X-1), instead of a number. Existing rombel keep their
 * name: penanda is filled from nomor ("1"). nomor stays, nullable and no
 * longer written; dropping it needs a later, approved migration.
 *
 * MariaDB DDL is not transactional: every piece is done only when missing,
 * so a run that stopped halfway can simply be run again, and the data is
 * checked before penanda becomes NOT NULL.
 */
return new class extends Migration
{
    private const string INDEKS = 'rombel_tahun_ajaran_id_tingkat_penanda_unique';

    public function up(): void
    {
        if (! Schema::hasColumn('rombel', 'penanda')) {
            Schema::table('rombel', function (Blueprint $table): void {
                $table->string('penanda', 3)->nullable()->after('tingkat');
            });
        }

        DB::table('rombel')->whereNull('penanda')->whereNotNull('nomor')->update(['penanda' => DB::raw('CAST(nomor AS CHAR)')]);

        $kosong = DB::table('rombel')->whereNull('penanda')->count();

        if ($kosong > 0) {
            throw new RuntimeException("{$kosong} rombel tidak punya nomor maupun penanda; rapikan dulu sebelum migrate.");
        }

        Schema::table('rombel', function (Blueprint $table): void {
            $table->string('penanda', 3)->nullable(false)->change();
            $table->unsignedTinyInteger('nomor')->nullable()->change();
        });

        if (! Schema::hasIndex('rombel', self::INDEKS, 'unique')) {
            Schema::table('rombel', function (Blueprint $table): void {
                $table->unique(['tahun_ajaran_id', 'tingkat', 'penanda'], self::INDEKS);
            });
        }
    }

    /**
     * Only possible while every rombel still has a number: a rombel named
     * with letters has none to go back to.
     */
    public function down(): void
    {
        $tanpaNomor = DB::table('rombel')->whereNull('nomor')->count();

        if ($tanpaNomor > 0) {
            throw new RuntimeException("{$tanpaNomor} rombel tidak punya nomor (dinamai dengan huruf); migration ini tidak bisa dibatalkan.");
        }

        if (Schema::hasIndex('rombel', self::INDEKS, 'unique')) {
            Schema::table('rombel', function (Blueprint $table): void {
                $table->dropUnique(self::INDEKS);
            });
        }

        Schema::table('rombel', function (Blueprint $table): void {
            $table->unsignedTinyInteger('nomor')->nullable(false)->change();
        });

        if (Schema::hasColumn('rombel', 'penanda')) {
            Schema::table('rombel', function (Blueprint $table): void {
                $table->dropColumn('penanda');
            });
        }
    }
};
