<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * PresensiGerbang::statusSiswaPada selain status dan jam masuk juga memberi
 * menit_terlambat dan rombel_id catatan itu, supaya pemakai (poin otomatis)
 * tidak perlu membaca presensi_harian sendiri.
 */
class StatusSiswaPadaTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_status_siswa_pada_memuat_menit_terlambat_dan_rombel_id(): void
    {
        $this->seed(PeranDanIzinSeeder::class);
        $rombel = Rombel::factory()->create();
        $terlambat = Siswa::factory()->create();
        $alpa = Siswa::factory()->create();
        PresensiHarian::factory()->create(['siswa_id' => $terlambat->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Hadir, 'jam_masuk' => '07:27:00', 'menit_terlambat' => 12, 'sumber' => SumberPresensi::Manual, 'rombel_id' => $rombel->id]);
        PresensiHarian::factory()->create(['siswa_id' => $alpa->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null, 'sumber' => SumberPresensi::Otomatis, 'rombel_id' => null]);

        $hasil = app(PresensiGerbang::class)->statusSiswaPada('2026-12-07', [$terlambat->id, $alpa->id]);

        $this->assertSame(
            [
                $terlambat->id => ['hadir', '07:27:00', 12, $rombel->id],
                $alpa->id => ['alpa', null, null, null],
            ],
            array_map(fn (array $satu): array => [$satu['status']->value, $satu['jam_masuk'], $satu['menit_terlambat'], $satu['rombel_id']], $hasil),
        );
    }
}
