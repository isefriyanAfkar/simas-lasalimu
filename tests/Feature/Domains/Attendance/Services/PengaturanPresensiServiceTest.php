<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\FormatRfid;
use App\Domains\Attendance\Services\PengaturanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PengaturanPresensiServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
    }

    public function test_attendance_starts_with_no_start_date_and_decimal_rfid_readers(): void
    {
        $pengaturan = $this->segar();

        $this->assertNull($pengaturan->mulai_berlaku);
        $this->assertSame(FormatRfid::Desimal, $pengaturan->format_rfid);
    }

    public function test_an_operator_saves_the_settings_and_the_change_is_logged(): void
    {
        $operator = User::factory()->operator()->create();

        $this->service()->simpan($operator, ['mulai_berlaku' => '2026-12-01', 'format_rfid' => 'heksadesimal']);

        $pengaturan = $this->segar();
        $this->assertSame('2026-12-01', $pengaturan->mulai_berlaku);
        $this->assertSame(FormatRfid::Heksadesimal, $pengaturan->format_rfid);

        $activity = Activity::query()->where('event', 'pengaturan_presensi_diubah')->sole();
        $this->assertSame('presensi', $activity->log_name);
        $this->assertSame('Pengaturan presensi diubah', $activity->description);
        $this->assertTrue($activity->causer->is($operator));
        $this->assertSame(['mulai_berlaku' => '2026-12-01', 'format_rfid' => 'heksadesimal'], $activity->attribute_changes['attributes']);
        $this->assertSame(['mulai_berlaku' => null, 'format_rfid' => 'desimal'], $activity->attribute_changes['old']);
    }

    public function test_saving_without_changes_writes_no_log(): void
    {
        $operator = User::factory()->operator()->create();

        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'desimal']);

        $this->assertSame(0, Activity::query()->where('event', 'pengaturan_presensi_diubah')->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function dataTidakSah(): array
    {
        return [
            'tanggal salah' => [['mulai_berlaku' => '01-12-2026', 'format_rfid' => 'desimal'], 'mulai_berlaku'],
            'format rfid tak dikenal' => [['mulai_berlaku' => null, 'format_rfid' => 'biner'], 'format_rfid'],
            'format rfid kosong' => [['mulai_berlaku' => null, 'format_rfid' => null], 'format_rfid'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('dataTidakSah')]
    public function test_invalid_settings_are_rejected(array $data, string $field): void
    {
        try {
            $this->service()->simpan(User::factory()->operator()->create(), $data);
            $this->fail('Invalid settings were saved.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field], array_keys($exception->errors()));
        }

        $this->assertSame(FormatRfid::Desimal, $this->segar()->format_rfid);
    }

    public function test_a_user_without_the_permission_cannot_save(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->service()->simpan(User::factory()->create(), ['mulai_berlaku' => '2026-12-01', 'format_rfid' => 'desimal']);
    }

    private function segar(): PengaturanPresensi
    {
        app()->forgetInstance(PengaturanPresensi::class);

        return app(PengaturanPresensi::class);
    }

    private function service(): PengaturanPresensiService
    {
        return app(PengaturanPresensiService::class);
    }
}
