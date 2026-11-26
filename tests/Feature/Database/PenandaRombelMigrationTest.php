<?php

namespace Tests\Feature\Database;

use App\Domains\Academic\Models\TahunAjaran;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The migration that lets a rombel be named with letters (X-A) on a table
 * that already holds rombel named with numbers (X-1), as on staging: every
 * existing rombel keeps its name, nothing is deleted, and a run that
 * stopped halfway can simply be run again. Runs on committed data, because
 * MariaDB DDL ends any open transaction.
 */
class PenandaRombelMigrationTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }

    /**
     * A test that stops between down() and up() leaves the schema as it was
     * before the migration; it is put back before the tables are emptied.
     */
    protected function tearDown(): void
    {
        if (isset($this->app) && ! Schema::hasColumn('rombel', 'penanda')) {
            $this->migration()->up();
        }

        $this->tearDownTerkomit();
    }

    public function test_existing_rombel_keep_their_number_as_penanda_and_nomor_becomes_optional(): void
    {
        $migration = $this->migration();
        $migration->down();
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        DB::table('rombel')->insert([
            ['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'nomor' => 1, 'kapasitas' => 36],
            ['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 11, 'nomor' => 12, 'kapasitas' => null],
        ]);

        $migration->up();

        $this->assertSame(
            [['tingkat' => 10, 'nomor' => 1, 'penanda' => '1'], ['tingkat' => 11, 'nomor' => 12, 'penanda' => '12']],
            DB::table('rombel')->orderBy('tingkat')->get(['tingkat', 'nomor', 'penanda'])->map(fn (object $baris): array => (array) $baris)->all(),
        );
        $this->assertTrue(Schema::hasIndex('rombel', 'rombel_tahun_ajaran_id_tingkat_penanda_unique', 'unique'));

        DB::table('rombel')->insert(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->assertNull(DB::table('rombel')->where('penanda', 'A')->value('nomor'));
    }

    public function test_it_can_run_again_over_an_applied_schema_and_changes_nothing(): void
    {
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        DB::table('rombel')->insert(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'B']);

        $this->migration()->up();

        $this->assertSame(['B'], DB::table('rombel')->pluck('penanda')->all());
        $this->assertTrue(Schema::hasIndex('rombel', 'rombel_tahun_ajaran_id_tingkat_penanda_unique', 'unique'));
    }

    public function test_the_database_refuses_two_rombel_with_the_same_penanda_in_one_tingkat_and_school_year(): void
    {
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        DB::table('rombel')->insert(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);

        $this->expectExceptionMessageMatches('/rombel_tahun_ajaran_id_tingkat_penanda_unique/');

        DB::table('rombel')->insert(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_26_155203_add_penanda_to_rombel_table.php');
    }
}
