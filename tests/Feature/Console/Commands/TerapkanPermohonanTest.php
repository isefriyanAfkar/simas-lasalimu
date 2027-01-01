<?php

namespace Tests\Feature\Console\Commands;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Penerapan izin pada harinya. Izin dicatat Senin 7 Desember 2026 untuk
 * Selasa 8 Desember.
 */
class TerapkanPermohonanTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-07';
        $pengaturan->save();
        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
    }

    public function test_izin_mendatang_diterapkan_pada_harinya(): void
    {
        $this->catat($this->andi, '2026-12-08', '2026-12-09');
        $this->pukul('2026-12-08 00:15:00');

        $this->artisan('simas:terapkan-permohonan')
            ->expectsOutputToContain('1 tanggal diterapkan, 0 dilewati, 0 gagal.')
            ->assertSuccessful();

        $this->assertSame(StatusPresensi::Izin, $this->presensi($this->andi, '2026-12-08')?->status);
        $this->assertNull($this->presensi($this->andi, '2026-12-09'));
        $this->assertSame(['diterapkan', 'menunggu'], $this->statusHari());
    }

    public function test_hari_yang_gagal_dicoba_lagi(): void
    {
        $this->catat($this->andi, '2026-12-08', '2026-12-08');
        PermohonanPresensiHari::query()->update(['status' => StatusPermohonanHari::Gagal]);
        $this->pukul('2026-12-08 00:15:00');

        $this->artisan('simas:terapkan-permohonan')->assertSuccessful();

        $this->assertSame(['diterapkan'], $this->statusHari());
    }

    public function test_permohonan_yang_dibatalkan_atau_ditolak_tidak_diterapkan(): void
    {
        $this->catat($this->andi, '2026-12-08', '2026-12-08');
        $this->catat($this->budi, '2026-12-08', '2026-12-08');
        PermohonanPresensi::query()->where('siswa_id', $this->andi->id)->update(['dibatalkan_pada' => now()]);
        PermohonanPresensi::query()->where('siswa_id', $this->budi->id)->update(['pemeriksaan' => 'ditolak']);
        $this->pukul('2026-12-08 00:15:00');

        $this->artisan('simas:terapkan-permohonan')->assertSuccessful();

        $this->assertSame(0, PresensiHarian::query()->count());
    }

    public function test_penutupan_menerapkan_izin_lebih_dulu(): void
    {
        $this->catat($this->andi, '2026-12-08', '2026-12-08');
        $this->pukul('2026-12-08 18:00:00');

        $this->artisan('simas:tutup-presensi')->assertSuccessful();

        $this->assertSame(StatusPresensi::Izin, $this->presensi($this->andi, '2026-12-08')?->status);
        $this->assertSame(StatusPresensi::Alpa, $this->presensi($this->budi, '2026-12-08')?->status);
    }

    public function test_penutupan_tetap_berjalan_bila_penerapan_galat(): void
    {
        $this->pukul('2026-12-07 18:00:00');
        $this->mock(PermohonanPresensiService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('terapkanYangJatuhTempo')->once()->andThrow(new RuntimeException('Basis data sibuk.'));
        });

        $this->artisan('simas:tutup-presensi')->assertSuccessful();

        $this->assertSame(StatusPresensi::Alpa, $this->presensi($this->andi, '2026-12-07')?->status);
    }

    public function test_dijadwalkan_tiap_seperempat_jam_tanpa_tumpang_tindih(): void
    {
        $jadwal = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'simas:terapkan-permohonan'));

        $this->assertNotNull($jadwal);
        $this->assertSame('*/15 * * * *', $jadwal->expression);
        $this->assertTrue($jadwal->withoutOverlapping);
        $this->assertSame(10, $jadwal->expiresAt);
    }

    private function catat(Siswa $siswa, string $mulai, string $selesai): PermohonanPresensi
    {
        return app(PermohonanPresensiService::class)->catat($this->sari->user, [
            'siswa_id' => $siswa->id, 'jenis' => 'izin', 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai, 'alasan' => 'Acara keluarga',
        ]);
    }

    private function pukul(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
    }

    private function presensi(Siswa $siswa, string $tanggal): ?PresensiHarian
    {
        return PresensiHarian::query()->where('siswa_id', $siswa->id)->where('tanggal', $tanggal)->first();
    }

    /**
     * @return list<string>
     */
    private function statusHari(): array
    {
        return PermohonanPresensiHari::query()->orderBy('tanggal')->get()
            ->map(fn (PermohonanPresensiHari $hari): string => $hari->status->value)->all();
    }
}
