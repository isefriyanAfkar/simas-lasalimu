<?php

namespace Tests\Feature\Filament\Resources\HariLiburs;

use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\HariLiburs\HariLiburResource;
use App\Filament\Resources\HariLiburs\Pages\CreateHariLibur;
use App\Filament\Resources\HariLiburs\Pages\EditHariLibur;
use App\Filament\Resources\HariLiburs\Pages\ListHariLiburs;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class HariLiburResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
    }

    public function test_operator_opens_the_list_newest_first(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get(HariLiburResource::getUrl('index'))
            ->assertOk()
            ->assertSeeText('Hari Libur');

        $lama = HariLibur::factory()->create(['tanggal_mulai' => '2026-08-17', 'tanggal_selesai' => '2026-08-17']);
        $baru = HariLibur::factory()->create(['tanggal_mulai' => '2026-12-25', 'tanggal_selesai' => '2026-12-25']);

        Livewire::test(ListHariLiburs::class)
            ->assertCanSeeTableRecords([$baru, $lama], inOrder: true);
    }

    public function test_a_user_without_role_cannot_open_any_page(): void
    {
        $libur = HariLibur::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->get(HariLiburResource::getUrl('index'))->assertForbidden();
        $this->get(HariLiburResource::getUrl('create'))->assertForbidden();
        $this->get(HariLiburResource::getUrl('edit', ['record' => $libur]))->assertForbidden();
    }

    public function test_operator_creates_a_holiday_through_the_form(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(CreateHariLibur::class)
            ->fillForm(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2027-01-02', 'kelompok' => 'siswa'])
            ->call('create')
            ->assertHasNoFormErrors();

        $libur = HariLibur::query()->sole();
        $this->assertSame(['Libur Semester', '2026-12-21', '2027-01-02', 'siswa'], [$libur->nama, $libur->tanggal_mulai->toDateString(), $libur->tanggal_selesai->toDateString(), $libur->kelompok?->value]);
    }

    public function test_a_rule_broken_in_the_service_shows_on_its_field(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(CreateHariLibur::class)
            ->fillForm(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2026-12-20'])
            ->call('create')
            ->assertHasFormErrors(['tanggal_selesai']);

        $this->assertSame(0, HariLibur::query()->count());
    }

    public function test_operator_changes_and_deletes_a_holiday(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $libur = HariLibur::factory()->create(['nama' => 'Libur Natal', 'tanggal_mulai' => '2026-12-25', 'tanggal_selesai' => '2026-12-25']);

        Livewire::test(EditHariLibur::class, ['record' => $libur->getRouteKey()])
            ->fillForm(['nama' => 'Hari Natal'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Hari Natal', $libur->refresh()->nama);

        Livewire::test(ListHariLiburs::class)
            ->callAction(TestAction::make('hapus')->table($libur));

        $this->assertSame(0, HariLibur::query()->count());
    }

    public function test_a_change_refused_for_a_closed_day_shows_as_a_notification(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $libur = HariLibur::factory()->create(['nama' => 'Libur Natal', 'tanggal_mulai' => '2026-12-25', 'tanggal_selesai' => '2026-12-25', 'kelompok' => 'siswa']);
        PenutupanPresensi::query()->create(['tanggal' => '2026-12-25', 'kelompok' => 'siswa', 'hari_sekolah' => false, 'jumlah_alpa' => 0, 'jumlah_tanpa_pulang' => 0, 'ditutup_pada' => '2026-12-25 17:01:00']);
        $pesan = 'Presensi Siswa tanggal 2026-12-25 sudah ditutup sebagai hari tanpa sekolah, jadi tidak bisa dijadikan hari sekolah lagi. Kalau memang ada sekolah pada tanggal itu, isi presensi manual.';

        Livewire::test(EditHariLibur::class, ['record' => $libur->getRouteKey()])
            ->fillForm(['tanggal_mulai' => '2026-12-26', 'tanggal_selesai' => '2026-12-26'])
            ->call('save')
            ->assertNotified($pesan);
        Livewire::test(ListHariLiburs::class)
            ->callAction(TestAction::make('hapus')->table($libur))
            ->assertNotified($pesan);

        $this->assertSame('2026-12-25', $libur->refresh()->tanggal_mulai->toDateString());
    }
}
