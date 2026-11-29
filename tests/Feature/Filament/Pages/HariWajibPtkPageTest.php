<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Attendance\Enums\Hari;
use App\Domains\Attendance\Services\HariWajibPtkService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Filament\Pages\KelolaHariWajibPtk;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class HariWajibPtkPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_operator_sees_each_active_staff_member_with_their_days(): void
    {
        $ptk = Ptk::factory()->create();
        app(HariWajibPtkService::class)->ubah(User::factory()->operator()->create(), $ptk, ['hari' => [1, 2]]);

        $this->actingAs(User::factory()->operator()->create())
            ->get(KelolaHariWajibPtk::getUrl())
            ->assertOk()
            ->assertSeeText('Hari Wajib Presensi PTK');

        Livewire::test(KelolaHariWajibPtk::class)
            ->assertCanSeeTableRecords([$ptk])
            ->assertTableColumnStateSet('hari_wajib', 'Senin, Selasa', $ptk);
    }

    public function test_a_petugas_and_a_device_get_403(): void
    {
        foreach ([Peran::PetugasPresensi, Peran::PerangkatPresensi] as $peran) {
            $user = User::factory()->create();
            $user->assignRole($peran->value);

            $this->actingAs($user)->get(KelolaHariWajibPtk::getUrl())->assertForbidden();
        }
    }

    public function test_operator_changes_the_days_of_one_person(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $ptk = Ptk::factory()->create();

        Livewire::test(KelolaHariWajibPtk::class)
            ->callAction(TestAction::make('ubah')->table($ptk), ['hari' => ['1', '5']])
            ->assertHasNoFormErrors();

        $this->assertSame([Hari::Senin, Hari::Jumat], app(HariWajibPtkService::class)->hariWajib($ptk));
    }
}
