<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * PresensiGerbang::siswaDanTanggal: siswa dan tanggal sebuah catatan
 * presensi harian, untuk pendengar poin otomatis. Catatan PTK dan catatan
 * yang tidak ada tidak menghasilkan apa pun.
 */
class SiswaDanTanggalTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_catatan_siswa_memberi_siswa_id_dan_tanggal(): void
    {
        $this->seed(PeranDanIzinSeeder::class);
        $siswa = Siswa::factory()->create();
        $catatan = PresensiHarian::factory()->create(['siswa_id' => $siswa->id, 'tanggal' => '2026-12-07']);

        $this->assertSame(['siswa_id' => $siswa->id, 'tanggal' => '2026-12-07'], app(PresensiGerbang::class)->siswaDanTanggal($catatan->id));
    }

    public function test_catatan_ptk_dan_catatan_yang_tidak_ada_memberi_null(): void
    {
        $this->seed(PeranDanIzinSeeder::class);
        $ptk = Ptk::factory()->create();
        $catatan = PresensiHarian::factory()->create(['ptk_id' => $ptk->id, 'siswa_id' => null, 'kelompok' => KelompokPresensi::Ptk, 'tanggal' => '2026-12-07']);

        $this->assertNull(app(PresensiGerbang::class)->siswaDanTanggal($catatan->id));
        $this->assertNull(app(PresensiGerbang::class)->siswaDanTanggal(999999));
    }
}
