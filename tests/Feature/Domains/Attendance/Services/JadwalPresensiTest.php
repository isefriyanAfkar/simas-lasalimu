<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\JadwalHarian;
use App\Domains\Attendance\Services\JadwalPresensi;
use App\Domains\Foundation\Enums\Hari;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 2026-12-01 is a Tuesday, 2026-12-05 a Saturday.
 */
class JadwalPresensiTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Semester::factory()->create(['tanggal_mulai' => '2026-07-01', 'tanggal_selesai' => '2027-06-30']);
    }

    public function test_a_weekday_uses_the_weekly_times(): void
    {
        WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Selasa->value)->update(['batas_masuk' => '07:30:00']);

        $jadwal = $this->jadwal(KelompokPresensi::Siswa, '2026-12-01');

        $this->assertTrue($jadwal->hariSekolah());
        $this->assertSame(['06:00:00', '07:30:00', '14:00:00', '17:00:00'], $this->jam($jadwal));
        $this->assertNull($jadwal->libur);
        $this->assertNull($jadwal->pengecualian);
    }

    public function test_saturday_is_not_a_school_day_by_default(): void
    {
        $jadwal = $this->jadwal(KelompokPresensi::Siswa, '2026-12-05');

        $this->assertFalse($jadwal->hariSekolah());
        $this->assertNull($jadwal->jam);
        $this->assertNull($jadwal->libur);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function tanggalSekitarLibur(): array
    {
        return [
            'sehari sebelum' => ['2026-12-20', true],
            'hari pertama' => ['2026-12-21', false],
            'hari terakhir' => ['2026-12-23', false],
            'sehari sesudah' => ['2026-12-24', true],
        ];
    }

    #[DataProvider('tanggalSekitarLibur')]
    public function test_a_holiday_covers_its_first_and_last_day(string $tanggal, bool $hariSekolah): void
    {
        WaktuPresensi::query()->update(['hari_sekolah' => true, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '14:00:00', 'batas_pulang' => '17:00:00']);
        $libur = HariLibur::factory()->create(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2026-12-23', 'kelompok' => null]);

        $jadwal = $this->jadwal(KelompokPresensi::Ptk, $tanggal);

        $this->assertSame($hariSekolah, $jadwal->hariSekolah());
        $this->assertSame($hariSekolah ? null : $libur->getKey(), $jadwal->libur?->getKey());
    }

    public function test_a_holiday_for_students_leaves_staff_at_work(): void
    {
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01', 'kelompok' => KelompokPresensi::Siswa]);

        $this->assertFalse($this->jadwal(KelompokPresensi::Siswa, '2026-12-01')->hariSekolah());
        $this->assertTrue($this->jadwal(KelompokPresensi::Ptk, '2026-12-01')->hariSekolah());
    }

    public function test_an_exception_replaces_the_weekly_times_for_its_group(): void
    {
        $pengecualian = PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-01', 'kelompok' => KelompokPresensi::Siswa, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '10:00:00', 'batas_pulang' => '12:00:00']);

        $siswa = $this->jadwal(KelompokPresensi::Siswa, '2026-12-01');

        $this->assertSame(['06:00:00', '07:15:00', '10:00:00', '12:00:00'], $this->jam($siswa));
        $this->assertSame($pengecualian->getKey(), $siswa->pengecualian?->getKey());
        $this->assertSame(['06:00:00', '07:15:00', '14:00:00', '17:00:00'], $this->jam($this->jadwal(KelompokPresensi::Ptk, '2026-12-01')));
    }

    public function test_an_exception_turns_a_saturday_into_a_school_day(): void
    {
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-05', 'kelompok' => KelompokPresensi::Siswa, 'mulai_masuk' => '06:30:00', 'batas_masuk' => '07:00:00', 'mulai_pulang' => '11:00:00', 'batas_pulang' => '12:00:00']);

        $this->assertSame(['06:30:00', '07:00:00', '11:00:00', '12:00:00'], $this->jam($this->jadwal(KelompokPresensi::Siswa, '2026-12-05')));
    }

    public function test_a_holiday_wins_over_an_exception(): void
    {
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-01', 'kelompok' => KelompokPresensi::Siswa]);
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01', 'kelompok' => null]);

        $jadwal = $this->jadwal(KelompokPresensi::Siswa, '2026-12-01');

        $this->assertFalse($jadwal->hariSekolah());
        $this->assertNotNull($jadwal->libur);
    }

    /**
     * Each date uses the weekly version in force on it: the latest one whose
     * berlaku_mulai is on or before the date, or the first version.
     */
    public function test_a_date_uses_the_weekly_version_in_force_on_that_date(): void
    {
        $awal = WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Senin->value)->sole();
        WaktuPresensi::query()->create([...$awal->only(['hari_sekolah', 'mulai_masuk', 'mulai_pulang', 'batas_pulang']), 'kelompok' => 'siswa', 'hari' => Hari::Senin->value, 'batas_masuk' => '07:30:00', 'berlaku_mulai' => '2026-12-14']);
        WaktuPresensi::query()->create([...$awal->only(['hari_sekolah', 'mulai_masuk', 'mulai_pulang', 'batas_pulang']), 'kelompok' => 'siswa', 'hari' => Hari::Senin->value, 'batas_masuk' => '07:45:00', 'berlaku_mulai' => '2027-01-04']);
        WaktuPresensi::query()->create(['kelompok' => 'siswa', 'hari' => Hari::Sabtu->value, 'hari_sekolah' => true, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:00:00', 'mulai_pulang' => '11:00:00', 'batas_pulang' => '12:00:00', 'berlaku_mulai' => '2026-12-14']);

        $this->assertSame('07:15:00', $this->jadwal(KelompokPresensi::Siswa, '2026-12-07')->jam?->batasMasuk);
        $this->assertSame('07:30:00', $this->jadwal(KelompokPresensi::Siswa, '2026-12-14')->jam?->batasMasuk);
        $this->assertSame('07:30:00', $this->jadwal(KelompokPresensi::Siswa, '2026-12-28')->jam?->batasMasuk);
        $this->assertSame('07:45:00', $this->jadwal(KelompokPresensi::Siswa, '2027-01-04')->jam?->batasMasuk);
        $this->assertSame('07:15:00', $this->jadwal(KelompokPresensi::Ptk, '2026-12-14')->jam?->batasMasuk);
        $this->assertFalse($this->jadwal(KelompokPresensi::Siswa, '2026-12-12')->hariSekolah());
        $this->assertTrue($this->jadwal(KelompokPresensi::Siswa, '2026-12-19')->hariSekolah());
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function saatSelesai(): array
    {
        return [
            'tanggal lampau' => ['2026-11-30', '2026-12-01 06:00:00', true],
            'hari ini, menit Batas pulang' => ['2026-12-01', '2026-12-01 17:00:59', false],
            'hari ini, menit sesudahnya' => ['2026-12-01', '2026-12-01 17:01:00', true],
            'hari ini tanpa sekolah' => ['2026-12-05', '2026-12-05 06:00:00', true],
            'tanggal mendatang' => ['2026-12-02', '2026-12-01 18:00:00', false],
        ];
    }

    /**
     * Presensi sebuah tanggal selesai sesudah menit Batas pulang; tanggal
     * lampau dan hari ini tanpa sekolah sudah selesai.
     */
    #[DataProvider('saatSelesai')]
    public function test_presensi_selesai_sesudah_menit_batas_pulang(string $tanggal, string $sekarang, bool $selesai): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($sekarang, 'Asia/Makassar'));

        try {
            $jadwalPresensi = app(JadwalPresensi::class);

            $this->assertSame($selesai, $jadwalPresensi->sudahSelesai($jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    /**
     * @return list<string>
     */
    private function jam(JadwalHarian $jadwal): array
    {
        $this->assertNotNull($jadwal->jam);

        return [$jadwal->jam->mulaiMasuk, $jadwal->jam->batasMasuk, $jadwal->jam->mulaiPulang, $jadwal->jam->batasPulang];
    }

    private function jadwal(KelompokPresensi $kelompok, string $tanggal): JadwalHarian
    {
        return app(JadwalPresensi::class)->untuk($kelompok, $tanggal);
    }
}
