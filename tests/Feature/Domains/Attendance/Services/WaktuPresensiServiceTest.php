<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\Hari;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\WaktuPresensiService;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class WaktuPresensiServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_the_migration_writes_a_week_for_each_group_with_monday_to_friday_as_school_days(): void
    {
        $baris = WaktuPresensi::query()->orderBy('kelompok')->orderBy('hari')->get()
            ->map(fn (WaktuPresensi $waktu): array => [$waktu->kelompok->value, $waktu->hari->value, $waktu->hari_sekolah, $waktu->mulai_masuk, $waktu->batas_masuk, $waktu->mulai_pulang, $waktu->batas_pulang])
            ->all();

        $hariSekolah = fn (string $kelompok, int $hari): array => [$kelompok, $hari, true, '06:00:00', '07:15:00', '14:00:00', '17:00:00'];
        $libur = fn (string $kelompok, int $hari): array => [$kelompok, $hari, false, null, null, null, null];

        $this->assertSame([
            $hariSekolah('ptk', 1), $hariSekolah('ptk', 2), $hariSekolah('ptk', 3), $hariSekolah('ptk', 4), $hariSekolah('ptk', 5), $libur('ptk', 6), $libur('ptk', 7),
            $hariSekolah('siswa', 1), $hariSekolah('siswa', 2), $hariSekolah('siswa', 3), $hariSekolah('siswa', 4), $hariSekolah('siswa', 5), $libur('siswa', 6), $libur('siswa', 7),
        ], $baris);
    }

    public function test_a_school_day_is_saved_with_its_four_times(): void
    {
        $sabtu = $this->baris(KelompokPresensi::Siswa, Hari::Sabtu);

        $this->service()->ubah($sabtu, ['hari_sekolah' => true, 'mulai_masuk' => '06:30', 'batas_masuk' => '07:00', 'mulai_pulang' => '11:30:00', 'batas_pulang' => '13:00']);

        $sabtu->refresh();
        $this->assertTrue($sabtu->hari_sekolah);
        $this->assertSame(['06:30:00', '07:00:00', '11:30:00', '13:00:00'], [$sabtu->mulai_masuk, $sabtu->batas_masuk, $sabtu->mulai_pulang, $sabtu->batas_pulang]);
        $this->assertFalse($this->baris(KelompokPresensi::Ptk, Hari::Sabtu)->hari_sekolah);
    }

    public function test_a_day_that_is_not_a_school_day_keeps_no_times(): void
    {
        $senin = $this->baris(KelompokPresensi::Ptk, Hari::Senin);

        $this->service()->ubah($senin, ['hari_sekolah' => false, 'mulai_masuk' => '06:30', 'batas_masuk' => '07:00', 'mulai_pulang' => '11:30', 'batas_pulang' => '13:00']);

        $senin->refresh();
        $this->assertFalse($senin->hari_sekolah);
        $this->assertSame([null, null, null, null], [$senin->mulai_masuk, $senin->batas_masuk, $senin->mulai_pulang, $senin->batas_pulang]);
    }

    /**
     * @return array<string, array{array<string, string>, string|null, string|null}>
     */
    public static function urutanJam(): array
    {
        return [
            'batas masuk sama dengan mulai masuk' => [['mulai_masuk' => '07:00', 'batas_masuk' => '07:00'], 'batas_masuk', 'Batas masuk harus sesudah mulai masuk.'],
            'batas masuk sebelum mulai masuk' => [['mulai_masuk' => '07:00', 'batas_masuk' => '06:59'], 'batas_masuk', 'Batas masuk harus sesudah mulai masuk.'],
            'mulai pulang sebelum batas masuk' => [['batas_masuk' => '07:15', 'mulai_pulang' => '07:14'], 'mulai_pulang', 'Mulai pulang tidak boleh sebelum batas masuk.'],
            'mulai pulang sama dengan batas masuk' => [['batas_masuk' => '07:15', 'mulai_pulang' => '07:15'], null, null],
            'batas pulang sama dengan mulai pulang' => [['mulai_pulang' => '14:00', 'batas_pulang' => '14:00'], 'batas_pulang', 'Batas pulang harus sesudah mulai pulang.'],
            'batas pulang satu menit sesudah mulai pulang' => [['mulai_pulang' => '14:00', 'batas_pulang' => '14:01'], null, null],
        ];
    }

    /**
     * @param  array<string, string>  $ubahan
     */
    #[DataProvider('urutanJam')]
    public function test_the_four_times_must_follow_each_other(array $ubahan, ?string $field, ?string $pesan): void
    {
        $senin = $this->baris(KelompokPresensi::Siswa, Hari::Senin);
        $data = [...$this->jamBiasa(), ...$ubahan];

        try {
            $this->service()->ubah($senin, $data);
        } catch (ValidationException $exception) {
            $this->assertNotNull($field, 'Valid times were rejected: '.json_encode($exception->errors()));
            $this->assertSame([$field => [$pesan]], $exception->errors());
            $this->assertSame('07:15:00', $senin->refresh()->batas_masuk);

            return;
        }

        $this->assertNull($field, 'Times out of order were saved.');
        $this->assertSame($data['mulai_pulang'].':00', $senin->refresh()->mulai_pulang);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function jamTidakSah(): array
    {
        return [
            'tanpa nol di depan' => ['7:15'],
            'jam 24' => ['24:00'],
            'menit 60' => ['07:60'],
            'titik' => ['07.15'],
            'teks' => ['pagi'],
        ];
    }

    #[DataProvider('jamTidakSah')]
    public function test_a_time_must_be_written_as_hh_mm(mixed $jam): void
    {
        try {
            $this->service()->ubah($this->baris(KelompokPresensi::Siswa, Hari::Senin), [...$this->jamBiasa(), 'batas_masuk' => $jam]);
            $this->fail('An invalid time was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['batas_masuk' => ['Batas masuk harus berformat JJ:MM, misalnya 07:15.']], $exception->errors());
        }
    }

    public function test_a_school_day_needs_all_four_times(): void
    {
        try {
            $this->service()->ubah($this->baris(KelompokPresensi::Siswa, Hari::Senin), ['hari_sekolah' => true, 'mulai_masuk' => '06:00', 'batas_masuk' => '07:00', 'mulai_pulang' => '']);
            $this->fail('A school day without times was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['mulai_pulang', 'batas_pulang'], array_keys($exception->errors()));
        }
    }

    public function test_a_change_is_logged_with_old_and_new_times(): void
    {
        $this->actingAs($operator = User::factory()->operator()->create());
        $senin = $this->baris(KelompokPresensi::Siswa, Hari::Senin);

        $this->service()->ubah($senin, [...$this->jamBiasa(), 'batas_masuk' => '07:30']);

        $activity = Activity::query()->where('log_name', 'presensi')->sole();
        $this->assertTrue($activity->causer->is($operator));
        $this->assertTrue($activity->subject->is($senin));
        $this->assertSame('Waktu presensi diubah', $activity->description);
        $this->assertSame(['batas_masuk' => '07:30:00'], $activity->attribute_changes['attributes']);
        $this->assertSame(['batas_masuk' => '07:15:00'], $activity->attribute_changes['old']);
    }

    /**
     * @return array{hari_sekolah: bool, mulai_masuk: string, batas_masuk: string, mulai_pulang: string, batas_pulang: string}
     */
    private function jamBiasa(): array
    {
        return ['hari_sekolah' => true, 'mulai_masuk' => '06:00', 'batas_masuk' => '07:15', 'mulai_pulang' => '14:00', 'batas_pulang' => '17:00'];
    }

    private function baris(KelompokPresensi $kelompok, Hari $hari): WaktuPresensi
    {
        return WaktuPresensi::query()->where('kelompok', $kelompok->value)->where('hari', $hari->value)->sole();
    }

    private function service(): WaktuPresensiService
    {
        return app(WaktuPresensiService::class);
    }
}
