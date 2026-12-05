<?php

namespace Tests\Feature\Database;

use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Services\HariPelajaran;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\SlotJamPelajaran;
use App\Domains\Foundation\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\ContohPolaJamSeeder;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * ContohPolaJamSeeder: test data (not the school's) from the SMAN 1
 * Lasalimu roster, three patterns and the weekly schedule from the earliest
 * date allowed, written through the services, safe to run twice, refused in
 * production. Today is Monday 2026-12-07 at 06:30 WIB.
 */
class ContohPolaJamSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        config(['app.timezone' => 'Asia/Jakarta']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_monday_has_a_ceremony_and_seven_lessons(): void
    {
        User::factory()->superAdmin()->create();

        $this->seedContoh();

        $this->assertSame([
            [null, '07:00', '08:00', 'upacara'],
            [1, '08:00', '08:45', 'pelajaran'],
            [2, '08:45', '09:30', 'pelajaran'],
            [3, '09:30', '10:15', 'pelajaran'],
            [null, '10:15', '10:30', 'istirahat'],
            [4, '10:30', '11:15', 'pelajaran'],
            [5, '11:15', '12:00', 'pelajaran'],
            [6, '12:00', '12:45', 'pelajaran'],
            [7, '12:45', '13:30', 'pelajaran'],
            [null, '13:30', '13:45', 'apel'],
        ], $this->ringkas(app(JamPelajaran::class)->untuk('2026-12-07')));
    }

    public function test_tuesday_to_thursday_and_saturday_have_the_regular_day(): void
    {
        User::factory()->superAdmin()->create();

        $this->seedContoh();

        $reguler = [
            [null, '07:00', '07:15', 'apel'],
            [1, '07:15', '08:00', 'pelajaran'],
            [2, '08:00', '08:45', 'pelajaran'],
            [3, '08:45', '09:30', 'pelajaran'],
            [4, '09:30', '10:15', 'pelajaran'],
            [null, '10:15', '10:30', 'istirahat'],
            [5, '10:30', '11:15', 'pelajaran'],
            [6, '11:15', '12:00', 'pelajaran'],
            [7, '12:00', '12:45', 'pelajaran'],
            [8, '12:45', '13:30', 'pelajaran'],
            [null, '13:30', '13:45', 'apel'],
        ];

        foreach (['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-12'] as $tanggal) {
            $this->assertSame($reguler, $this->ringkas(app(JamPelajaran::class)->untuk($tanggal)), $tanggal);
        }
    }

    public function test_friday_has_six_lessons_and_sunday_none(): void
    {
        User::factory()->superAdmin()->create();

        $this->seedContoh();

        $this->assertSame([
            [null, '06:45', '07:00', 'apel'],
            [1, '07:00', '07:45', 'pelajaran'],
            [2, '07:45', '08:30', 'pelajaran'],
            [3, '08:30', '09:15', 'pelajaran'],
            [null, '09:15', '09:30', 'istirahat'],
            [4, '09:30', '10:15', 'pelajaran'],
            [5, '10:15', '11:00', 'pelajaran'],
            [6, '11:00', '11:45', 'pelajaran'],
            [null, '11:45', '12:00', 'apel'],
        ], $this->ringkas(app(JamPelajaran::class)->untuk('2026-12-11')));
        $this->assertSame([], app(JamPelajaran::class)->untuk('2026-12-13')->slot);
    }

    /**
     * Saturday 2026-12-05 10:26 WITA, school day under way, empty schedule:
     * every day takes its pattern from today, except Saturday, whose pattern
     * (Reguler, from 07:15) would rewrite today under way and so holds from
     * tomorrow.
     */
    public function test_it_runs_while_a_school_day_is_under_way(): void
    {
        User::factory()->superAdmin()->create();
        $this->bekukanSabtuPagi();

        $this->seedContoh();

        $this->assertSame([
            1 => '2026-12-05',
            2 => '2026-12-05',
            3 => '2026-12-05',
            4 => '2026-12-05',
            5 => '2026-12-05',
            6 => '2026-12-06',
        ], $this->tanggalVersi());
        $this->assertSame([], app(JamPelajaran::class)->untuk('2026-12-05')->slot);
        $this->assertSame(8, app(JamPelajaran::class)->untuk('2026-12-12')->jumlahJamPelajaran());
    }

    /**
     * The state the failed run left: the three patterns, and versions from
     * today for Monday to Friday. A new run completes Saturday without an
     * error, and a third one adds nothing.
     */
    public function test_a_run_after_a_failed_one_completes_the_rest(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $this->bekukanSabtuPagi();
        $this->seedContoh();
        PolaJamMingguan::query()->where('hari', 6)->delete();
        $this->assertSame(5, PolaJamMingguan::query()->count());

        $this->seedContoh();

        $this->assertSame([3, 6], [PolaJam::query()->count(), PolaJamMingguan::query()->count()]);
        $this->assertSame('2026-12-06', $this->tanggalVersi()[6]);

        $jumlahLog = Activity::query()->count();
        $this->seedContoh();
        $this->assertSame([6, $jumlahLog], [PolaJamMingguan::query()->count(), Activity::query()->count()]);
        $this->assertNotNull($superAdmin->fresh());
    }

    public function test_a_second_run_creates_nothing(): void
    {
        User::factory()->superAdmin()->create();
        $this->seedContoh();
        $jumlah = [PolaJam::query()->count(), PolaJamMingguan::query()->count(), Activity::query()->count()];

        $this->seedContoh();

        $this->assertSame([3, 6], [$jumlah[0], $jumlah[1]]);
        $this->assertSame($jumlah, [PolaJam::query()->count(), PolaJamMingguan::query()->count(), Activity::query()->count()]);
    }

    public function test_it_needs_a_super_admin_to_act_as(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Buat akun super admin dulu (php artisan simas:buat-super-admin).');

        $this->seedContoh();
    }

    public function test_it_is_refused_in_production(): void
    {
        User::factory()->superAdmin()->create();
        $this->app['env'] = 'production';

        try {
            $this->seedContoh();
            $this->fail('Expected the seeder to be refused.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Seeder contoh pola jam tidak boleh dijalankan di production.', $exception->getMessage());
        }

        $this->assertSame(0, PolaJam::query()->count());
    }

    private function bekukanSabtuPagi(): void
    {
        config(['app.timezone' => 'Asia/Makassar']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:26:00', 'Asia/Makassar'));
    }

    /**
     * @return array<int, string> day of the week => berlaku_mulai
     */
    private function tanggalVersi(): array
    {
        return PolaJamMingguan::query()
            ->orderBy('hari')
            ->get()
            ->mapWithKeys(fn (PolaJamMingguan $versi): array => [$versi->hari->value => $versi->berlaku_mulai->toDateString()])
            ->all();
    }

    private function seedContoh(): void
    {
        $this->artisan('db:seed', ['--class' => ContohPolaJamSeeder::class, '--force' => true])->assertSuccessful();
    }

    /**
     * @return list<array{int|null, string, string, string}>
     */
    private function ringkas(HariPelajaran $hari): array
    {
        return array_map(fn (SlotJamPelajaran $slot): array => [$slot->jamKe, $slot->mulai, $slot->selesai, $slot->jenis->value], $hari->slot);
    }
}
