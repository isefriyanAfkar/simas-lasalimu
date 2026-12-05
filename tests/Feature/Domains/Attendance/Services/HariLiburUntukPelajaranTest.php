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

    public function test_a_range_names_each_holiday_date_inside_it_by_the_same_rule(): void
    {
        HariLibur::factory()->create(['nama' => 'Libur Awal', 'tanggal_mulai' => '2026-12-17', 'tanggal_selesai' => '2026-12-19', 'kelompok' => KelompokPresensi::Siswa]);
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-22', 'tanggal_selesai' => '2026-12-22', 'kelompok' => KelompokPresensi::Ptk]);
        HariLibur::factory()->create(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2026-12-31', 'kelompok' => null]);

        $this->assertSame([
            '2026-12-18' => 'Libur Awal',
            '2026-12-19' => 'Libur Awal',
            '2026-12-21' => 'Libur Semester',
            '2026-12-22' => 'Libur Semester',
            '2026-12-23' => 'Libur Semester',
        ], app(HariLiburPelajaran::class)->liburAntara('2026-12-18', '2026-12-23'));
    }

    public function test_a_reversed_range_has_no_holidays(): void
    {
        HariLibur::factory()->create(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2026-12-23', 'kelompok' => null]);

        $this->assertSame([], app(HariLiburPelajaran::class)->liburAntara('2026-12-23', '2026-12-21'));
    }
}
