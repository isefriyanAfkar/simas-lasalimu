<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\SumberPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Siswa;
use Database\Seeders\AturanPoinSeeder;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pemeriksaan pemakaian oleh poin kesiswaan (catatan_poin, ringkasan_poin,
 * tindak_lanjut_poin, skorsing_siswa) sebelum tahun ajaran atau rombel dihapus.
 */
class PemakaianPoinTest extends TestCase
{
    use LazilyRefreshDatabase;

    private TahunAjaran $tahunAjaran;

    private TahunAjaran $lain;

    private Semester $semester;

    private Rombel $rombel;

    private Siswa $siswa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->seed(AturanPoinSeeder::class);

        $this->tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->lain = TahunAjaran::factory()->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24']);
        $this->semester = Semester::factory()->for($this->tahunAjaran)->create();
        $this->rombel = Rombel::factory()->for($this->lain)->create();
        $this->siswa = Siswa::factory()->create();
    }

    public function test_a_school_year_with_point_records_cannot_be_deleted(): void
    {
        $this->buatCatatan(['tahun_ajaran_id' => $this->tahunAjaran->id]);
        $this->buatCatatan(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tanggal' => '2026-08-04']);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 2 catatan poin dan tidak bisa dihapus.');
    }

    public function test_a_school_year_whose_semester_has_point_records_cannot_be_deleted(): void
    {
        $this->buatCatatan(['tahun_ajaran_id' => $this->lain->id, 'semester_id' => $this->semester->id]);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 1 catatan poin dan tidak bisa dihapus.');
    }

    public function test_a_school_year_with_only_a_point_summary_cannot_be_deleted(): void
    {
        DB::table('ringkasan_poin')->insert(['siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 1 ringkasan poin dan tidak bisa dihapus.');
    }

    public function test_a_school_year_with_only_a_point_follow_up_cannot_be_deleted(): void
    {
        DB::table('tindak_lanjut_poin')->insert([
            'siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'tahap' => 1, 'total_saat_tercapai' => 25,
            'tercapai_pada' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 1 tindak lanjut poin dan tidak bisa dihapus.');
    }

    public function test_a_school_year_with_all_kinds_names_each_count(): void
    {
        $this->buatCatatan(['tahun_ajaran_id' => $this->tahunAjaran->id]);
        DB::table('ringkasan_poin')->insert(['siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('tindak_lanjut_poin')->insert([
            'siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'tahap' => 1, 'total_saat_tercapai' => 25,
            'tercapai_pada' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 1 catatan poin, 1 ringkasan poin, dan 1 tindak lanjut poin dan tidak bisa dihapus.');
    }

    public function test_a_school_year_with_only_suspensions_cannot_be_deleted(): void
    {
        SkorsingSiswa::factory()->create(['siswa_id' => $this->siswa->id, 'rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->tahunAjaran->id]);
        SkorsingSiswa::factory()->create(['siswa_id' => $this->siswa->id, 'rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-11']);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 2 skorsing dan tidak bisa dihapus.');
    }

    public function test_a_school_year_with_a_point_follow_up_and_suspensions_names_each_count(): void
    {
        DB::table('tindak_lanjut_poin')->insert([
            'siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'tahap' => 80, 'total_saat_tercapai' => 85,
            'tercapai_pada' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        SkorsingSiswa::factory()->create(['siswa_id' => $this->siswa->id, 'rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->tahunAjaran->id]);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 1 tindak lanjut poin dan 1 skorsing dan tidak bisa dihapus.');
    }

    public function test_a_rombel_used_by_suspensions_cannot_be_deleted(): void
    {
        SkorsingSiswa::factory()->create(['siswa_id' => $this->siswa->id, 'rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->lain->id]);
        SkorsingSiswa::factory()->create(['siswa_id' => $this->siswa->id, 'rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->lain->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-11']);

        try {
            app(RombelService::class)->delete($this->rombel);
            $this->fail('Rombel dengan skorsing terhapus.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame("Rombel {$this->rombel->nama} sudah dipakai oleh 2 skorsing dan tidak bisa dihapus.", $exception->getMessage());
        }

        $this->assertNotNull(Rombel::query()->find($this->rombel->id));
    }

    public function test_a_school_year_without_points_is_still_deleted_even_when_another_has_them(): void
    {
        $this->buatCatatan(['tahun_ajaran_id' => $this->lain->id, 'semester_id' => Semester::factory()->for($this->lain)->create()->id]);

        app(TahunAjaranService::class)->delete(User::factory()->superAdmin()->create(), $this->tahunAjaran);

        $this->assertNull(TahunAjaran::query()->find($this->tahunAjaran->id));
    }

    public function test_a_rombel_used_by_point_records_cannot_be_deleted(): void
    {
        $this->buatCatatan(['rombel_id' => $this->rombel->id]);
        $this->buatCatatan(['rombel_id' => $this->rombel->id, 'tanggal' => '2026-08-04']);

        try {
            app(RombelService::class)->delete($this->rombel);
            $this->fail('Rombel dengan catatan poin terhapus.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame("Rombel {$this->rombel->nama} sudah dipakai oleh 2 catatan poin dan tidak bisa dihapus.", $exception->getMessage());
        }

        $this->assertNotNull(Rombel::query()->find($this->rombel->id));
    }

    public function test_a_rombel_without_points_is_still_deleted(): void
    {
        $this->buatCatatan(['rombel_id' => Rombel::factory()->for($this->lain)->create(['penanda' => 'B'])->id]);

        app(RombelService::class)->delete($this->rombel);

        $this->assertNull(Rombel::query()->find($this->rombel->id));
    }

    private function assertTahunAjaranDitolak(string $pesan): void
    {
        try {
            app(TahunAjaranService::class)->delete(User::factory()->superAdmin()->create(), $this->tahunAjaran);
            $this->fail('Tahun ajaran dengan poin terhapus.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }

        $this->assertNotNull(TahunAjaran::query()->find($this->tahunAjaran->id));
    }

    /**
     * @param  array<string, mixed>  $ganti
     */
    private function buatCatatan(array $ganti = []): CatatanPoin
    {
        $aturan = AturanPoin::query()->where('kode', 'II.B.1')->sole();

        return CatatanPoin::query()->create([
            'jenis' => JenisPoin::Pelanggaran,
            'siswa_id' => $this->siswa->id,
            'tahun_ajaran_id' => $this->lain->id,
            'semester_id' => Semester::query()->where('tahun_ajaran_id', $this->lain->id)->value('id') ?? Semester::factory()->for($this->lain)->create()->id,
            'rombel_id' => $this->rombel->id,
            'aturan_poin_id' => $aturan->id,
            'tanggal' => '2026-08-03',
            'poin' => $aturan->poin,
            'rahasia' => false,
            'sumber' => SumberPoin::Manual,
            ...$ganti,
        ]);
    }
}
