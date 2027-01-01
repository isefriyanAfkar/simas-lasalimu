<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Pemeriksaan pemakaian oleh permohonan izin dan sakit sebelum tahun ajaran
 * atau rombel dihapus.
 */
class PemakaianPermohonanTest extends TestCase
{
    use LazilyRefreshDatabase;

    private TahunAjaran $tahunAjaran;

    private TahunAjaran $lain;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);

        $this->tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->lain = TahunAjaran::factory()->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24']);
        $this->rombel = Rombel::factory()->for($this->lain)->create();
    }

    public function test_rombel_yang_dipakai_permohonan_tidak_bisa_dihapus(): void
    {
        $this->buatPermohonan($this->lain, $this->rombel);
        $this->buatPermohonan($this->lain, $this->rombel);

        try {
            app(RombelService::class)->delete($this->rombel);
            $this->fail('Rombel dengan permohonan terhapus.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame("Rombel {$this->rombel->nama} sudah dipakai oleh 2 permohonan izin dan tidak bisa dihapus.", $exception->getMessage());
        }

        $this->assertNotNull(Rombel::query()->find($this->rombel->id));
    }

    public function test_tahun_ajaran_yang_dipakai_permohonan_tidak_bisa_dihapus(): void
    {
        $this->buatPermohonan($this->tahunAjaran);

        try {
            app(TahunAjaranService::class)->delete(User::factory()->superAdmin()->create(), $this->tahunAjaran);
            $this->fail('Tahun ajaran dengan permohonan terhapus.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Tahun ajaran 2026/2027 sudah dipakai oleh 1 permohonan izin dan tidak bisa dihapus.', $exception->getMessage());
        }

        $this->assertNotNull(TahunAjaran::query()->find($this->tahunAjaran->id));
    }

    public function test_yang_tidak_dipakai_tetap_bisa_dihapus(): void
    {
        $lainnya = Rombel::factory()->for($this->lain)->create(['penanda' => 'B']);
        $this->buatPermohonan($this->lain, $lainnya);

        app(RombelService::class)->delete($this->rombel);
        app(TahunAjaranService::class)->delete(User::factory()->superAdmin()->create(), $this->tahunAjaran);

        $this->assertNull(Rombel::query()->find($this->rombel->id));
        $this->assertNull(TahunAjaran::query()->find($this->tahunAjaran->id));
    }

    private function buatPermohonan(TahunAjaran $tahunAjaran, ?Rombel $rombel = null): PermohonanPresensi
    {
        return PermohonanPresensi::factory()->create(['tahun_ajaran_id' => $tahunAjaran->id, 'rombel_id' => $rombel?->id]);
    }
}
