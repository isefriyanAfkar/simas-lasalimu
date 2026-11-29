<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\Hari;
use App\Domains\Attendance\Services\HariWajibPtkService;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class HariWajibPtkServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_a_staff_member_must_attend_every_day_until_set_otherwise(): void
    {
        $ptk = Ptk::factory()->create();

        foreach (Hari::cases() as $hari) {
            $this->assertTrue($this->service()->wajib($ptk, $hari));
        }

        $this->assertSame([1, 2, 3, 4, 5, 6, 7], array_map(fn (Hari $hari): int => $hari->value, $this->service()->hariWajib($ptk)));
    }

    public function test_the_days_are_set_per_person_and_logged(): void
    {
        $operator = User::factory()->operator()->create();
        $ptk = Ptk::factory()->create();
        $lain = Ptk::factory()->create();

        $this->service()->ubah($operator, $ptk, ['hari' => ['1', 3, 5]]);

        $this->assertSame([Hari::Senin, Hari::Rabu, Hari::Jumat], $this->service()->hariWajib($ptk));
        $this->assertFalse($this->service()->wajib($ptk, Hari::Selasa));
        $this->assertTrue($this->service()->wajib($lain, Hari::Selasa));
        $log = Activity::query()->where('event', 'hari_wajib_ptk_diubah')->sole();
        $this->assertTrue($log->causer->is($operator));
        $this->assertTrue($log->subject->is($ptk));
        $this->assertSame(['hari_wajib' => 'Senin, Rabu, Jumat'], $log->attribute_changes['attributes']);
        $this->assertSame(['hari_wajib' => 'Senin, Selasa, Rabu, Kamis, Jumat, Sabtu, Minggu'], $log->attribute_changes['old']);
    }

    public function test_a_staff_member_may_have_no_day_at_all(): void
    {
        $ptk = Ptk::factory()->create();

        $this->service()->ubah(User::factory()->operator()->create(), $ptk, ['hari' => []]);

        $this->assertSame([], $this->service()->hariWajib($ptk));
    }

    public function test_a_day_outside_monday_to_sunday_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()->ubah(User::factory()->operator()->create(), Ptk::factory()->create(), ['hari' => [0, 8]]);
    }

    public function test_the_staff_expected_on_a_day_are_the_active_ones_whose_days_include_it(): void
    {
        $biasa = Ptk::factory()->create();
        $tanpaSelasa = Ptk::factory()->create();
        $denganSelasa = Ptk::factory()->create();
        Ptk::factory()->create(['status' => StatusPtk::Pensiun]);
        $operator = User::factory()->operator()->create();
        $this->service()->ubah($operator, $tanpaSelasa, ['hari' => [1, 3]]);
        $this->service()->ubah($operator, $denganSelasa, ['hari' => [2]]);

        $this->assertEqualsCanonicalizing([$biasa->id, $denganSelasa->id], $this->service()->queryPtkWajib(Hari::Selasa)->pluck('ptk.id')->all());
    }

    private function service(): HariWajibPtkService
    {
        return app(HariWajibPtkService::class);
    }
}
