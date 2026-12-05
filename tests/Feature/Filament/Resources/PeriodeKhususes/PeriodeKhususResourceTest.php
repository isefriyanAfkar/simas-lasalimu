<?php

namespace Tests\Feature\Filament\Resources\PeriodeKhususes;

use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PeriodeKhususes\Pages\CreatePeriodeKhusus;
use App\Filament\Resources\PeriodeKhususes\Pages\EditPeriodeKhusus;
use App\Filament\Resources\PeriodeKhususes\Pages\ListPeriodeKhususes;
use App\Filament\Resources\PeriodeKhususes\PeriodeKhususResource;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Today is Monday 2026-12-07 at 06:30 WIB. The weekly schedule since
 * 2026-11-02: Monday to Thursday and Saturday Reguler (8 lessons), Friday
 * Jumat (6 lessons), Sunday nothing.
 */
class PeriodeKhususResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    /**
     * @var array<string, PolaJam>
     */
    private array $pola = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        config(['app.timezone' => 'Asia/Jakarta']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        $this->operator = User::factory()->operator()->create();

        foreach (['Reguler' => 8, 'Jumat' => 6, 'Ramadan Jumat' => 4] as $nama => $jumlah) {
            $this->pola[$nama] = $this->buatPola($nama, $jumlah);
        }

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Sabtu] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $this->pola['Reguler']->getKey()]);
        }

        PolaJamMingguan::query()->create(['hari' => Hari::Jumat, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $this->pola['Jumat']->getKey()]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_operator_opens_the_list(): void
    {
        $this->actingAs($this->operator)
            ->get(PeriodeKhususResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Periode Khusus');
    }

    public function test_petugas_presensi_and_a_user_without_role_cannot_open_the_screens(): void
    {
        $periode = $this->periode('2027-02-08', '2027-03-09');
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        foreach ([$petugas, User::factory()->create()] as $user) {
            $this->actingAs($user);
            $this->get(PeriodeKhususResource::getUrl('index'))->assertForbidden();
            $this->get(PeriodeKhususResource::getUrl('create'))->assertForbidden();
            $this->get(PeriodeKhususResource::getUrl('edit', ['record' => $periode]))->assertForbidden();
        }
    }

    public function test_a_new_period_starts_with_the_days_of_the_weekly_schedule(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(CreatePeriodeKhusus::class)
            ->assertSchemaStateSet(['hari' => [
                1 => (string) $this->pola['Reguler']->getKey(),
                2 => (string) $this->pola['Reguler']->getKey(),
                3 => (string) $this->pola['Reguler']->getKey(),
                4 => (string) $this->pola['Reguler']->getKey(),
                5 => (string) $this->pola['Jumat']->getKey(),
                6 => (string) $this->pola['Reguler']->getKey(),
                7 => 'tanpa',
            ]]);
    }

    public function test_fewer_lessons_are_shown_and_must_be_confirmed_before_saving(): void
    {
        $this->actingAs($this->operator);

        $halaman = Livewire::test(CreatePeriodeKhusus::class)
            ->fillForm(['nama' => 'Ramadan', 'tanggal_mulai' => '2027-02-08', 'tanggal_selesai' => '2027-03-09'])
            ->set('data.hari.5', (string) $this->pola['Ramadan Jumat']->getKey())
            ->assertSeeText('Jumat: 4 jam pelajaran, biasanya 6')
            ->assertFormFieldVisible('konfirmasi')
            ->call('create')
            ->assertHasFormErrors(['konfirmasi']);

        $this->assertSame(0, PeriodeKhusus::query()->count());

        $halaman->fillForm(['konfirmasi' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $periode = PeriodeKhusus::query()->sole();
        $this->assertSame('Ramadan', $periode->nama);
        $this->assertSame($this->pola['Ramadan Jumat']->getKey(), $periode->hari()->where('hari', 5)->sole()->pola_jam_id);
        $this->assertNull($periode->hari()->where('hari', 7)->sole()->pola_jam_id);
    }

    public function test_no_confirmation_is_shown_when_no_day_has_fewer_lessons(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(CreatePeriodeKhusus::class)
            ->fillForm(['nama' => 'Ujian', 'tanggal_mulai' => '2027-02-08', 'tanggal_selesai' => '2027-02-12'])
            ->assertFormFieldHidden('konfirmasi')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(1, PeriodeKhusus::query()->count());
    }

    public function test_the_list_shows_the_dates_and_whether_a_period_has_started(): void
    {
        $this->actingAs($this->operator);
        $selesai = $this->periode('2026-11-01', '2026-11-20');
        $berjalan = $this->periode('2026-12-01', '2026-12-20');
        $terjadwal = $this->periode('2027-02-08', '2027-03-09');

        Livewire::test(ListPeriodeKhususes::class)
            ->assertTableColumnFormattedStateSet('rentang', '8 Feb 2027 – 9 Mar 2027', $terjadwal)
            ->assertTableColumnFormattedStateSet('status', 'Selesai', $selesai)
            ->assertTableColumnFormattedStateSet('status', 'Berjalan', $berjalan)
            ->assertTableColumnFormattedStateSet('status', 'Terjadwal', $terjadwal)
            ->assertActionHidden(TestAction::make('hapus')->table($berjalan))
            ->assertActionVisible(TestAction::make('hapus')->table($terjadwal))
            ->callAction(TestAction::make('hapus')->table($terjadwal))
            ->assertNotified('Periode khusus Ramadan dihapus');

        $this->assertNull($terjadwal->fresh());
    }

    public function test_an_empty_list_explains_the_first_step(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(ListPeriodeKhususes::class)
            ->assertSeeText(['Belum ada periode khusus', 'Buat periode untuk Ramadan atau minggu ujian.']);
    }

    public function test_the_delete_confirmation_states_the_consequence(): void
    {
        $this->actingAs($this->operator);
        $terjadwal = $this->periode('2027-02-08', '2027-03-09');

        Livewire::test(ListPeriodeKhususes::class)
            ->mountAction(TestAction::make('hapus')->table($terjadwal))
            ->assertMountedActionModalSee('Periode Ramadan dihapus; jadwal mingguan berlaku seperti biasa.');
    }

    /**
     * 06:30, before today's first slot: a period from today has not started,
     * so it is Terjadwal and may be deleted; at 07:10 the weekly Monday has
     * started, so deleting it would rewrite today and Hapus is hidden.
     */
    public function test_a_period_from_today_is_scheduled_and_deletable_until_today_would_change_under_way(): void
    {
        $this->actingAs($this->operator);
        $siang = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Siang', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '14:00']]]);
        $periode = $this->periode('2026-12-07', '2026-12-13', $siang);

        Livewire::test(ListPeriodeKhususes::class)
            ->assertTableColumnFormattedStateSet('status', 'Terjadwal', $periode)
            ->assertActionVisible(TestAction::make('hapus')->table($periode));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 07:10:00', 'Asia/Jakarta'));

        Livewire::test(ListPeriodeKhususes::class)
            ->assertActionHidden(TestAction::make('hapus')->table($periode));
    }

    /**
     * A new period's days follow the weekly schedule in force on its start
     * date, as soon as the date is chosen; a day the operator already
     * changed is kept.
     */
    public function test_the_days_of_a_new_period_follow_the_schedule_on_its_start_date(): void
    {
        $this->actingAs($this->operator);
        $panjang = $this->buatPola('Panjang', 9);
        PolaJamMingguan::query()->create(['hari' => Hari::Jumat, 'berlaku_mulai' => '2027-02-01', 'pola_jam_id' => $panjang->getKey()]);

        Livewire::test(CreatePeriodeKhusus::class)
            ->set('data.hari.1', 'tanpa')
            ->set('data.tanggal_mulai', '2027-02-08')
            ->assertSchemaStateSet(['hari' => [
                1 => 'tanpa',
                2 => (string) $this->pola['Reguler']->getKey(),
                3 => (string) $this->pola['Reguler']->getKey(),
                4 => (string) $this->pola['Reguler']->getKey(),
                5 => (string) $panjang->getKey(),
                6 => (string) $this->pola['Reguler']->getKey(),
                7 => 'tanpa',
            ]]);
    }

    /**
     * Sunday 2026-12-06 10:26 WIB has no lessons. A new period starts today
     * by default; giving Sunday a pattern whose first slot has passed moves
     * the start to tomorrow.
     */
    public function test_a_new_period_starts_on_the_earliest_date_for_its_days(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 10:26:00', 'Asia/Jakarta'));
        $this->actingAs($this->operator);

        Livewire::test(CreatePeriodeKhusus::class)
            ->assertSchemaStateSet(['tanggal_mulai' => '2026-12-06'])
            ->set('data.hari.7', (string) $this->pola['Reguler']->getKey())
            ->assertSchemaStateSet(['tanggal_mulai' => '2026-12-07']);
    }

    public function test_a_started_period_shows_its_start_and_days_as_fixed_and_may_end_earlier(): void
    {
        $this->actingAs($this->operator);
        $berjalan = $this->periode('2026-12-01', '2026-12-20');

        Livewire::test(EditPeriodeKhusus::class, ['record' => $berjalan->getRouteKey()])
            ->assertFormFieldDisabled('tanggal_mulai')
            ->assertFormFieldDisabled('hari.1')
            ->assertFormFieldEnabled('tanggal_selesai')
            ->fillForm(['tanggal_selesai' => '2026-12-10', 'konfirmasi' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('2026-12-10', $berjalan->fresh()->tanggal_selesai->toDateString());
    }

    /**
     * shield:generate would otherwise overwrite the hand-written
     * PeriodeKhususPolicy.
     */
    public function test_the_resource_is_excluded_from_shield(): void
    {
        $this->assertContains(PeriodeKhususResource::class, config('filament-shield.resources.exclude'));
    }

    /**
     * A period stored directly; every day follows Reguler unless another
     * pattern is given.
     */
    private function periode(string $mulai, string $selesai, ?PolaJam $pola = null): PeriodeKhusus
    {
        $periode = PeriodeKhusus::query()->create(['nama' => 'Ramadan', 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);

        foreach (Hari::cases() as $hari) {
            HariPeriodeKhusus::query()->create(['periode_khusus_id' => $periode->getKey(), 'hari' => $hari, 'pola_jam_id' => ($pola ?? $this->pola['Reguler'])->getKey()]);
        }

        return $periode;
    }

    private function buatPola(string $nama, int $jumlah): PolaJam
    {
        $slot = [];

        for ($i = 0; $i < $jumlah; $i++) {
            $slot[] = [
                'jenis' => 'pelajaran',
                'mulai' => CarbonImmutable::parse('2026-12-07 07:00')->addMinutes($i * 30)->format('H:i'),
                'selesai' => CarbonImmutable::parse('2026-12-07 07:00')->addMinutes(($i + 1) * 30)->format('H:i'),
            ];
        }

        return app(PolaJamService::class)->buat($this->operator, ['nama' => $nama, 'slot' => $slot]);
    }
}
