<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\ZonaWaktu;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Providers\AppServiceProvider;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ZonaWaktuSekolahTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_the_default_school_time_zone_is_wita(): void
    {
        $this->assertSame(ZonaWaktu::Wita, app(PengaturanSekolah::class)->zona_waktu);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function zonaDanJam(): array
    {
        return [
            'WIB' => ['Asia/Jakarta', '2026-12-02', '06:30'],
            'WITA' => ['Asia/Makassar', '2026-12-02', '07:30'],
            'WIT' => ['Asia/Jayapura', '2026-12-02', '08:30'],
        ];
    }

    #[DataProvider('zonaDanJam')]
    public function test_after_saving_the_school_clock_follows_the_chosen_zone(string $zona, string $tanggal, string $jam): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 23:30:00', 'UTC'));

        $this->simpan(['zona_waktu' => $zona]);

        $this->assertSame($zona, config('app.timezone'));
        $this->assertSame($zona, date_default_timezone_get());
        $this->assertSame($tanggal, app(WaktuSekolah::class)->hariIni());
        $this->assertSame($jam, app(WaktuSekolah::class)->sekarang()->format('H:i'));
        $this->assertSame($tanggal, today()->toDateString());
    }

    public function test_late_evening_in_wib_is_already_tomorrow_in_wita(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 16:30:00', 'UTC'));

        $this->simpan(['zona_waktu' => 'Asia/Jakarta']);
        $this->assertSame('2026-12-01', app(WaktuSekolah::class)->hariIni());

        $this->simpan(['zona_waktu' => 'Asia/Makassar']);
        $this->assertSame('2026-12-02', app(WaktuSekolah::class)->hariIni());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function zonaTidakSah(): array
    {
        return [
            'zona lain' => ['Asia/Tokyo'],
            'UTC' => ['UTC'],
            'kosong' => [''],
            'null' => [null],
        ];
    }

    #[DataProvider('zonaTidakSah')]
    public function test_only_the_three_indonesian_zones_are_accepted(mixed $zona): void
    {
        try {
            $this->simpan(['zona_waktu' => $zona]);
            $this->fail('An invalid time zone was saved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('zona_waktu', $exception->errors());
        }

        $this->assertSame(ZonaWaktu::Wita, $this->freshSettings()->zona_waktu);
    }

    public function test_saving_without_a_zone_keeps_the_stored_one(): void
    {
        $this->simpan(['zona_waktu' => 'Asia/Jayapura']);

        $this->simpan([]);

        $this->assertSame(ZonaWaktu::Wit, $this->freshSettings()->zona_waktu);
    }

    public function test_a_zone_change_is_logged_with_old_and_new_values(): void
    {
        $this->simpan(['zona_waktu' => 'Asia/Jakarta']);

        $activity = Activity::query()->where('event', 'pengaturan_sekolah_diubah')->latest('id')->firstOrFail();
        $this->assertSame('Asia/Jakarta', $activity->attribute_changes['attributes']['zona_waktu']);
        $this->assertSame('Asia/Makassar', $activity->attribute_changes['old']['zona_waktu']);
    }

    public function test_booting_applies_the_stored_school_zone(): void
    {
        DB::table('settings')->where('group', 'sekolah')->where('name', 'zona_waktu')->update(['payload' => json_encode('Asia/Jayapura')]);
        app()->forgetInstance(PengaturanSekolah::class);
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');

        (new AppServiceProvider(app()))->boot();

        $this->assertSame('Asia/Jayapura', config('app.timezone'));
        $this->assertSame('Asia/Jayapura', date_default_timezone_get());
    }

    /**
     * Before the settings migration of the zone has run (the first deploy
     * of this version), the configured APP_TIMEZONE stays.
     */
    public function test_booting_before_the_zone_setting_exists_keeps_the_configured_zone(): void
    {
        DB::table('settings')->where('group', 'sekolah')->where('name', 'zona_waktu')->delete();
        app()->forgetInstance(PengaturanSekolah::class);
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');

        (new AppServiceProvider(app()))->boot();

        $this->assertSame('Asia/Jakarta', config('app.timezone'));
        $this->assertSame('Asia/Jakarta', date_default_timezone_get());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function simpan(array $data): void
    {
        app(PengaturanSekolahService::class)->simpan(User::factory()->superAdmin()->create(), ['nama_sekolah' => 'SMA Negeri 1 Lasalimu', ...$data]);
    }

    private function freshSettings(): PengaturanSekolah
    {
        app()->forgetInstance(PengaturanSekolah::class);

        return app(PengaturanSekolah::class);
    }
}
