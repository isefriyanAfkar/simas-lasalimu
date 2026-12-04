<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Services\HariLiburPelajaran;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Services\HariLiburUntukPelajaran;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HariLiburUntukPelajaranTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_lesson_schedule_reads_holidays_through_this_class(): void
    {
        $this->assertInstanceOf(HariLiburUntukPelajaran::class, app(HariLiburPelajaran::class));
    }

    /**
     * Without teachers nobody teaches, so a holiday for staff only stops the
     * lessons too.
     *
     * @return array<string, array{KelompokPresensi|null}>
     */
    public static function semuaJenisLibur(): array
    {
        return [
            'semua kelompok' => [null],
            'khusus siswa' => [KelompokPresensi::Siswa],
            'khusus PTK' => [KelompokPresensi::Ptk],
        ];
    }

    #[DataProvider('semuaJenisLibur')]
    public function test_every_kind_of_holiday_counts(?KelompokPresensi $kelompok): void
    {
        HariLibur::factory()->create(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2026-12-23', 'kelompok' => $kelompok]);

        $this->assertSame('Libur Semester', app(HariLiburPelajaran::class)->liburPada('2026-12-21'));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function tanggalSekitarLibur(): array
    {
        return [
            'sehari sebelum' => ['2026-12-20', null],
            'hari pertama' => ['2026-12-21', 'Libur Semester'],
            'hari terakhir' => ['2026-12-23', 'Libur Semester'],
            'sehari sesudah' => ['2026-12-24', null],
        ];
    }

    #[DataProvider('tanggalSekitarLibur')]
    public function test_a_holiday_covers_its_first_and_last_day(string $tanggal, ?string $nama): void
    {
        HariLibur::factory()->create(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2026-12-23', 'kelompok' => null]);

        $this->assertSame($nama, app(HariLiburPelajaran::class)->liburPada($tanggal));
    }

    public function test_of_overlapping_holidays_the_one_that_starts_first_is_named(): void
    {
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-22', 'tanggal_selesai' => '2026-12-22', 'kelompok' => KelompokPresensi::Ptk]);
        HariLibur::factory()->create(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2026-12-23', 'kelompok' => null]);

        $this->assertSame('Libur Semester', app(HariLiburPelajaran::class)->liburPada('2026-12-22'));
    }
}
