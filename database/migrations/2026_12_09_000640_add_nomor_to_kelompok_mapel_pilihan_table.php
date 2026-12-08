<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nomor kelompok mapel pilihan, urut per semester, tingkat, dan mapel
 * ("BIO 2" di roster), ditetapkan KelompokMapelPilihanService saat kelompok
 * dibuat dan tidak berubah sesudahnya. Kelompok yang sudah ada diberi nomor
 * berurutan menurut nama secara alami ("Bio 2" sebelum "Bio 10"), lalu id.
 *
 * DDL MariaDB tidak transaksional: setiap bagian hanya dikerjakan kalau
 * belum ada, jadi migration yang berhenti di tengah cukup dijalankan ulang.
 */
return new class extends Migration
{
    private const string INDEKS = 'kelompok_mapel_pilihan_nomor_unik';

    public function up(): void
    {
        if (! Schema::hasColumn('kelompok_mapel_pilihan', 'nomor')) {
            Schema::table('kelompok_mapel_pilihan', function (Blueprint $table): void {
                $table->unsignedSmallInteger('nomor')->nullable()->after('nama');
            });
        }

        $kelompok = DB::table('kelompok_mapel_pilihan')->orderBy('id')->get(['id', 'semester_id', 'tingkat', 'mata_pelajaran_id', 'nama', 'nomor']);

        foreach ($kelompok->groupBy(fn (object $satu): string => "{$satu->semester_id}-{$satu->tingkat}-{$satu->mata_pelajaran_id}") as $sekelompok) {
            $nomor = (int) $sekelompok->max('nomor');
            $tanpaNomor = $sekelompok->whereNull('nomor')->sort(fn (object $a, object $b): int => strnatcasecmp($a->nama, $b->nama) ?: $a->id <=> $b->id);

            foreach ($tanpaNomor as $satu) {
                DB::table('kelompok_mapel_pilihan')->where('id', $satu->id)->update(['nomor' => ++$nomor]);
            }
        }

        Schema::table('kelompok_mapel_pilihan', function (Blueprint $table): void {
            $table->unsignedSmallInteger('nomor')->nullable(false)->change();
        });

        if (! Schema::hasIndex('kelompok_mapel_pilihan', self::INDEKS, 'unique')) {
            Schema::table('kelompok_mapel_pilihan', function (Blueprint $table): void {
                $table->unique(['semester_id', 'tingkat', 'mata_pelajaran_id', 'nomor'], self::INDEKS);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('kelompok_mapel_pilihan', self::INDEKS, 'unique')) {
            Schema::table('kelompok_mapel_pilihan', function (Blueprint $table): void {
                $table->dropUnique(self::INDEKS);
            });
        }

        if (Schema::hasColumn('kelompok_mapel_pilihan', 'nomor')) {
            Schema::table('kelompok_mapel_pilihan', function (Blueprint $table): void {
                $table->dropColumn('nomor');
            });
        }
    }
};
