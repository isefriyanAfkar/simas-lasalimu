<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\RekapPresensiKelas;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * RekapPresensiKelas::bolosSiswaPada: jumlah pertemuan berstatus bolos
 * seorang siswa pada satu tanggal dan rombel yang tersimpan di baris itu.
 */
class BolosSiswaPadaTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_bolos_siswa_pada_menghitung_pertemuan_bolos_dan_rombel_saat_kejadian(): void
    {
        $this->seed(PeranDanIzinSeeder::class);
        $rombelLama = Rombel::factory()->create();
        $rombelLain = Rombel::factory()->create();
        $siswa = Siswa::factory()->create();
        $lain = Siswa::factory()->create();

        $this->kehadiran($siswa, $rombelLama, '2026-12-07', 1, 'bolos');
        $this->kehadiran($siswa, $rombelLama, '2026-12-07', 2, 'bolos');
        $this->kehadiran($siswa, $rombelLama, '2026-12-07', 3, 'hadir');
        $this->kehadiran($siswa, $rombelLama, '2026-12-08', 1, 'bolos');
        $this->kehadiran($lain, $rombelLain, '2026-12-07', 1, 'bolos');

        $pembaca = app(RekapPresensiKelas::class);

        $this->assertSame(['jumlah_blok' => 2, 'rombel_id' => $rombelLama->id], $pembaca->bolosSiswaPada('2026-12-07', $siswa->id));
        $this->assertSame(['jumlah_blok' => 1, 'rombel_id' => $rombelLain->id], $pembaca->bolosSiswaPada('2026-12-07', $lain->id));
        $this->assertSame(['jumlah_blok' => 0, 'rombel_id' => null], $pembaca->bolosSiswaPada('2026-12-09', $siswa->id));
    }

    public function test_rombel_siswa_pada_memberi_rombel_kehadiran_kelas_apa_pun_hari_itu(): void
    {
        $this->seed(PeranDanIzinSeeder::class);
        $rombel = Rombel::factory()->create();
        $siswa = Siswa::factory()->create();
        $this->kehadiran($siswa, $rombel, '2026-12-07', 1, 'hadir');

        $pembaca = app(RekapPresensiKelas::class);

        $this->assertSame($rombel->id, $pembaca->rombelSiswaPada('2026-12-07', $siswa->id));
        $this->assertNull($pembaca->rombelSiswaPada('2026-12-08', $siswa->id));
    }

    private function kehadiran(Siswa $siswa, Rombel $rombel, string $tanggal, int $jam, string $status): void
    {
        $pertemuan = PertemuanKelas::factory()->create(['tanggal' => $tanggal, 'jam_mulai_ke' => $jam, 'jam_selesai_ke' => $jam, 'rombel_id' => $rombel->id]);
        KehadiranKelas::query()->create(['pertemuan_kelas_id' => $pertemuan->id, 'siswa_id' => $siswa->id, 'rombel_id' => $rombel->id, 'status' => $status]);
    }
}
