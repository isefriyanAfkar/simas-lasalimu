<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Services\HariLiburService;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class HariLiburServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_a_holiday_range_is_saved_with_its_name_tidied(): void
    {
        $libur = $this->service()->tambah(['nama' => "  Libur\u{00A0}  Semester ", 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2027-01-02', 'kelompok' => null]);

        $this->assertSame(['Libur Semester', '2026-12-21', '2027-01-02', null], [$libur->nama, $libur->tanggal_mulai->toDateString(), $libur->tanggal_selesai->toDateString(), $libur->kelompok]);
    }

    public function test_a_holiday_without_an_end_date_lasts_one_day(): void
    {
        $libur = $this->service()->tambah(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-11-25', 'tanggal_selesai' => null]);

        $this->assertSame('2026-11-25', $libur->tanggal_selesai->toDateString());
        $this->assertNull($libur->kelompok);
    }

    public function test_a_holiday_can_be_for_one_group_only(): void
    {
        $libur = $this->service()->tambah(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2027-01-02', 'kelompok' => 'siswa']);

        $this->assertSame(KelompokPresensi::Siswa, $libur->kelompok);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function dataTidakSah(): array
    {
        return [
            'selesai sebelum mulai' => [['tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2026-12-20'], 'tanggal_selesai', 'Tanggal selesai tidak boleh sebelum tanggal mulai.'],
            'nama kosong' => [['nama' => '   '], 'nama', 'Nama wajib diisi.'],
            'nama terlalu panjang' => [['nama' => str_repeat('a', 101)], 'nama', 'Nama maksimal berisi 100 karakter.'],
            'tanggal mulai kosong' => [['tanggal_mulai' => null], 'tanggal_mulai', 'Tanggal mulai wajib diisi.'],
            'format tanggal salah' => [['tanggal_mulai' => '21-12-2026'], 'tanggal_mulai', 'Tanggal mulai tidak cocok dengan format Y-m-d.'],
            'kelompok tak dikenal' => [['kelompok' => 'wali'], 'kelompok', 'Kelompok yang dipilih tidak valid.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $ubahan
     */
    #[DataProvider('dataTidakSah')]
    public function test_invalid_holidays_are_rejected(array $ubahan, string $field, string $pesan): void
    {
        app()->setLocale('id');

        try {
            $this->service()->tambah([...$this->dataSah(), ...$ubahan]);
            $this->fail('An invalid holiday was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field => [$pesan]], $exception->errors());
        }

        $this->assertSame(0, HariLibur::query()->count());
    }

    public function test_a_one_day_range_is_allowed(): void
    {
        $libur = $this->service()->tambah([...$this->dataSah(), 'tanggal_mulai' => '2026-12-25', 'tanggal_selesai' => '2026-12-25']);

        $this->assertSame('2026-12-25', $libur->tanggal_selesai->toDateString());
    }

    public function test_a_holiday_is_changed_and_deleted_and_the_log_keeps_its_name(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $libur = $this->service()->tambah($this->dataSah());

        $this->service()->ubah($libur, [...$this->dataSah(), 'nama' => 'Libur Natal']);
        $this->assertSame('Libur Natal', $libur->refresh()->nama);

        $this->service()->hapus($libur);

        $this->assertSame(0, HariLibur::query()->count());
        $this->assertSame(
            ['Hari libur dibuat', 'Hari libur diubah', 'Hari libur dihapus'],
            Activity::query()->where('log_name', 'presensi')->orderBy('id')->pluck('description')->all(),
        );
        $this->assertSame('Libur Natal (2026-12-24 s.d. 2026-12-26)', Activity::query()->where('log_name', 'presensi')->latest('id')->firstOrFail()->getProperty('label'));
    }

    /**
     * @return array{nama: string, tanggal_mulai: string, tanggal_selesai: string, kelompok: null}
     */
    private function dataSah(): array
    {
        return ['nama' => 'Cuti Bersama Natal', 'tanggal_mulai' => '2026-12-24', 'tanggal_selesai' => '2026-12-26', 'kelompok' => null];
    }

    private function service(): HariLiburService
    {
        return app(HariLiburService::class);
    }
}
