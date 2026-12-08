<?php

namespace Tests\Feature\Database;

use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\Semester;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Migration nomor kelompok mapel pilihan: kelompok yang sudah ada diberi
 * nomor per semester, tingkat, dan mapel, berurutan menurut nama alami
 * ("Bio 2" sebelum "Bio 10"); database menolak nomor ganda; dijalankan
 * ulang tidak mengubah apa pun. Berjalan di data yang ter-commit, karena
 * DDL MariaDB mengakhiri transaksi yang terbuka.
 */
class NomorKelompokMigrationTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }

    private const string INDEKS = 'kelompok_mapel_pilihan_nomor_unik';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    /**
     * Test yang berhenti di antara down() dan up() dikembalikan dulu
     * skemanya sebelum tabel dikosongkan.
     */
    protected function tearDown(): void
    {
        if (isset($this->app) && ! Schema::hasColumn('kelompok_mapel_pilihan', 'nomor')) {
            $this->migration()->up();
        }

        $this->tearDownTerkomit();
    }

    public function test_kelompok_lama_diberi_nomor_menurut_nama_alami_per_semester_tingkat_dan_mapel(): void
    {
        $this->migration()->down();
        $semester = Semester::factory()->create();
        $semesterLain = Semester::factory()->create();
        $bio = MataPelajaran::factory()->pilihan()->create(['kode' => 'BIO']);
        $fis = MataPelajaran::factory()->pilihan()->create(['kode' => 'FIS']);
        $ptk = Ptk::factory()->create();
        $kelompok = fn (Semester $dari, int $tingkat, MataPelajaran $mapel, string $nama): int => (int) DB::table('kelompok_mapel_pilihan')->insertGetId([
            'semester_id' => $dari->id, 'tingkat' => $tingkat, 'mata_pelajaran_id' => $mapel->id, 'nama' => $nama, 'ptk_id' => $ptk->id, 'jp' => 2,
        ]);

        $bio10 = $kelompok($semester, 11, $bio, 'Bio 10');
        $bio2 = $kelompok($semester, 11, $bio, 'Bio 2');
        $bio1 = $kelompok($semester, 11, $bio, 'bio 1');
        $bioXii = $kelompok($semester, 12, $bio, 'Bio Z');
        $fisika = $kelompok($semester, 11, $fis, 'Fisika');
        $bioLain = $kelompok($semesterLain, 11, $bio, 'Bio 9');

        $this->migration()->up();

        $this->assertSame(
            [$bio10 => 3, $bio2 => 2, $bio1 => 1, $bioXii => 1, $fisika => 1, $bioLain => 1],
            DB::table('kelompok_mapel_pilihan')->orderBy('id')->pluck('nomor', 'id')->map(fn (mixed $nomor): int => (int) $nomor)->all(),
        );
        $this->assertTrue(Schema::hasIndex('kelompok_mapel_pilihan', self::INDEKS, 'unique'));
    }

    public function test_dijalankan_ulang_tidak_mengubah_nomor(): void
    {
        $semester = Semester::factory()->create();
        $bio = MataPelajaran::factory()->pilihan()->create();
        DB::table('kelompok_mapel_pilihan')->insert([
            'semester_id' => $semester->id, 'tingkat' => 11, 'mata_pelajaran_id' => $bio->id, 'nama' => 'A', 'nomor' => 5, 'ptk_id' => Ptk::factory()->create()->id, 'jp' => 2,
        ]);

        $this->migration()->up();

        $this->assertSame([5], DB::table('kelompok_mapel_pilihan')->pluck('nomor')->map(fn (mixed $nomor): int => (int) $nomor)->all());
        $this->assertTrue(Schema::hasIndex('kelompok_mapel_pilihan', self::INDEKS, 'unique'));
    }

    public function test_database_menolak_nomor_ganda_di_semester_tingkat_dan_mapel_yang_sama(): void
    {
        $semester = Semester::factory()->create();
        $bio = MataPelajaran::factory()->pilihan()->create();
        $ptk = Ptk::factory()->create();
        $baris = ['semester_id' => $semester->id, 'tingkat' => 11, 'mata_pelajaran_id' => $bio->id, 'nomor' => 1, 'ptk_id' => $ptk->id, 'jp' => 2];
        DB::table('kelompok_mapel_pilihan')->insert([...$baris, 'nama' => 'A']);

        $this->expectExceptionMessageMatches('/'.self::INDEKS.'/');

        DB::table('kelompok_mapel_pilihan')->insert([...$baris, 'nama' => 'B']);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_09_000640_add_nomor_to_kelompok_mapel_pilihan_table.php');
    }
}
