<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Penerapan permohonan yang gagal tidak menahan penutupan gerbang, dan siswa
 * yang sudah tidak aktif tidak diberi izin pada tanggal mendatangnya.
 * Permohonan dicatat Senin 7 Desember 2026 pukul 07.10 oleh Sari, wali kelas
 * X-A.
 */
class PermohonanKetahananTest extends TestCase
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

    public function test_penerapan_satu_permohonan_gagal_penutupan_gerbang_tetap_selesai_untuk_semua_siswa(): void
    {
        $andi = $this->catat($this->andi, '2026-12-08');
        $budi = $this->catat($this->budi, '2026-12-08');
        $galat = true;
        PresensiHarian::creating(function (PresensiHarian $rekap) use (&$galat): void {
            if ($galat && (int) $rekap->siswa_id === (int) $this->budi->id && str_starts_with((string) $rekap->keterangan, 'Permohonan')) {
                throw new RuntimeException('Basis data sibuk.');
            }
        });
        $this->pukul('2026-12-08 18:00:00');

        $this->artisan('simas:tutup-presensi')->assertSuccessful();

        $this->assertSame(
            [StatusPresensi::Izin, StatusPresensi::Alpa, StatusPresensi::Alpa],
            array_map(fn (Siswa $siswa): ?StatusPresensi => $this->presensi($siswa, '2026-12-08')?->status, [$this->andi, $this->budi, $this->citra]),
        );
        $this->assertTrue(PenutupanPresensi::query()->where('tanggal', '2026-12-08')->exists());
        $this->assertSame(['diterapkan'], $this->statusHari($andi));
        $this->assertSame(['gagal'], $this->statusHari($budi));

        // Dicoba lagi sesudah galatnya hilang: alpa penutupan menjadi izin.
        $galat = false;
        app(PermohonanPresensiService::class)->terapkanYangJatuhTempo();

        $this->assertSame(StatusPresensi::Izin, $this->presensi($this->budi, '2026-12-08')?->status);
    }

    public function test_penerapan_permohonan_yang_melempar_seluruhnya_tidak_menahan_penutupan(): void
    {
        $this->partialMock(PermohonanPresensiService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('terapkanYangJatuhTempo')->once()->andThrow(new RuntimeException('Basis data sibuk.'));
        });
        $this->pukul('2026-12-07 18:00:00');

        $this->artisan('simas:tutup-presensi')->assertSuccessful();

        $this->assertSame(StatusPresensi::Alpa, $this->presensi($this->andi, '2026-12-07')?->status);
    }

    public function test_siswa_yang_sudah_keluar_tanggal_mendatangnya_tidak_diterapkan_dan_tidak_dicoba_terus(): void
    {
        $permohonan = $this->catat($this->andi, '2026-12-08', '2026-12-09');
        $this->andi->update(['status' => StatusSiswa::Keluar, 'tanggal_keluar' => '2026-12-07']);

        $this->pukul('2026-12-08 06:00:00');
        $this->assertSame(['diterapkan' => 0, 'dilewati' => 1, 'gagal' => 0], app(PermohonanPresensiService::class)->terapkanYangJatuhTempo());

        // Tanggal yang terlambat diproses (cron mati) tetap ditolak sesudah tanggal keluar.
        $this->pukul('2026-12-10 06:00:00');
        $this->assertSame(['diterapkan' => 0, 'dilewati' => 1, 'gagal' => 0], app(PermohonanPresensiService::class)->terapkanYangJatuhTempo());
        $this->assertSame(['diterapkan' => 0, 'dilewati' => 0, 'gagal' => 0], app(PermohonanPresensiService::class)->terapkanYangJatuhTempo());

        $this->assertSame(['dilewati', 'dilewati'], $this->statusHari($permohonan));
        $this->assertSame(
            ['Andi tidak aktif (Keluar).', 'Andi berstatus Keluar sejak 2026-12-07; presensi sesudah tanggal itu tidak bisa dicatat.'],
            $permohonan->hari()->get()->pluck('alasan_lewat')->all(),
        );
        $this->assertSame(0, PresensiHarian::query()->where('siswa_id', $this->andi->id)->count());
    }

    private function catat(Siswa $siswa, string $mulai, ?string $selesai = null): PermohonanPresensi
    {
        return app(PermohonanPresensiService::class)->catat($this->sari->user, [
            'siswa_id' => $siswa->id, 'jenis' => 'izin',
            'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai ?? $mulai, 'alasan' => 'Acara keluarga',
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
    private function statusHari(PermohonanPresensi $permohonan): array
    {
        return $permohonan->hari()->get()
            ->map(fn (PermohonanPresensiHari $hari): string => $hari->status->value)
            ->values()->all();
    }
}
