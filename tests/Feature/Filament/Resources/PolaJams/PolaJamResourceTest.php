<?php

namespace Tests\Feature\Filament\Resources\PolaJams;

use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\SlotPolaJam;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PolaJams\Pages\CreatePolaJam;
use App\Filament\Resources\PolaJams\Pages\EditPolaJam;
use App\Filament\Resources\PolaJams\Pages\ListPolaJams;
use App\Filament\Resources\PolaJams\PolaJamResource;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PolaJamResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        $this->operator = User::factory()->operator()->create();
    }

    public function test_operator_opens_the_list(): void
    {
        $this->actingAs($this->operator)
            ->get(PolaJamResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Pola Jam');
    }

    public function test_petugas_presensi_and_a_user_without_role_cannot_open_the_screens(): void
    {
        $pola = PolaJam::factory()->create();
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        foreach ([$petugas, User::factory()->create()] as $user) {
            $this->actingAs($user);
            $this->get(PolaJamResource::getUrl('index'))->assertForbidden();
            $this->get(PolaJamResource::getUrl('create'))->assertForbidden();
            $this->get(PolaJamResource::getUrl('edit', ['record' => $pola]))->assertForbidden();
        }
    }

    public function test_the_list_shows_the_number_of_lessons_and_the_span_of_the_day(): void
    {
        $this->actingAs($this->operator);
        $jumat = $this->pola('Jumat', [
            ['jenis' => 'apel', 'mulai' => '06:45', 'selesai' => '07:00'],
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'apel', 'mulai' => '11:45', 'selesai' => '12:00'],
        ]);

        Livewire::test(ListPolaJams::class)
            ->assertTableColumnFormattedStateSet('jumlah_jam_pelajaran', '2 jam pelajaran', $jumat)
            ->assertTableColumnFormattedStateSet('rentang', '06.45–12.00', $jumat);
    }

    public function test_operator_creates_a_pattern_with_its_slots_through_the_form(): void
    {
        $this->actingAs($this->operator);
        $undo = Repeater::fake();

        Livewire::test(CreatePolaJam::class)
            ->fillForm(['nama' => 'Jumat', 'slot' => [
                ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
                ['jenis' => 'apel', 'mulai' => '06:45', 'selesai' => '07:00'],
            ]])
            ->call('create')
            ->assertHasNoFormErrors();

        $undo();
        $pola = PolaJam::query()->sole();
        $this->assertSame('Jumat', $pola->nama);
        $this->assertSame(['06:45:00', '07:00:00'], $pola->slot->pluck('mulai')->all());
    }

    public function test_an_overlap_is_shown_on_the_slot_that_starts_later(): void
    {
        $this->actingAs($this->operator);
        $undo = Repeater::fake();

        Livewire::test(CreatePolaJam::class)
            ->fillForm(['nama' => 'Jumat', 'slot' => [
                ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
                ['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '08:15'],
            ]])
            ->call('create')
            ->assertHasFormErrors(['slot.1.mulai']);

        $undo();
        $this->assertSame(0, PolaJam::query()->count());
    }

    /**
     * The repeater keys its items by uuid, as in the browser (no
     * Repeater::fake). An overlap typed into the second slot shows on that
     * slot's start field and as a notification, so it is seen even when the
     * slot is off screen; nothing is saved.
     */
    public function test_an_overlap_typed_like_in_the_browser_shows_on_the_slot_and_as_a_notification(): void
    {
        $this->actingAs($this->operator);
        $pola = $this->pola('Salinan Senin', [
            ['jenis' => 'upacara', 'mulai' => '07:00', 'selesai' => '08:00'],
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'],
        ]);

        $halaman = Livewire::test(EditPolaJam::class, ['record' => $pola->getRouteKey()]);
        $kunci = array_keys($halaman->get('data.slot'));
        $this->assertDoesNotMatchRegularExpression('/^\d+$/', (string) $kunci[1]);

        $halaman->set("data.slot.{$kunci[1]}.mulai", '07:30')
            ->call('save')
            ->assertHasFormErrors(["slot.{$kunci[1]}.mulai" => 'Bertabrakan dengan slot Upacara 07.00–08.00.'])
            ->assertNotified('Pola jam belum disimpan');

        $this->assertSame(['07:00:00', '08:00:00'], $pola->fresh()->slot->pluck('mulai')->all());
    }

    public function test_an_overlap_in_a_new_pattern_shows_on_the_slot_with_uuid_keys(): void
    {
        $this->actingAs($this->operator);

        $halaman = Livewire::test(CreatePolaJam::class)->set('data.nama', 'Senin');
        $pertama = array_key_first($halaman->get('data.slot'));
        $halaman->set("data.slot.{$pertama}", ['jenis' => 'upacara', 'mulai' => '07:00', 'selesai' => '08:00'])
            ->callAction(TestAction::make('add')->schemaComponent('slot'));
        $kunci = array_keys($halaman->get('data.slot'));
        $this->assertCount(2, $kunci);
        $this->assertDoesNotMatchRegularExpression('/^\d+$/', (string) $kunci[1]);

        $halaman->set("data.slot.{$kunci[1]}", ['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '08:45'])
            ->call('create')
            ->assertHasFormErrors(["slot.{$kunci[1]}.mulai"])
            ->assertNotified('Pola jam belum disimpan');

        $this->assertSame(0, PolaJam::query()->count());
    }

    public function test_the_edit_form_shows_the_saved_slots_and_saves_changes_through_the_service(): void
    {
        $this->actingAs($this->operator);
        $pola = $this->pola('Jumat', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        $undo = Repeater::fake();

        Livewire::test(EditPolaJam::class, ['record' => $pola->getRouteKey()])
            ->assertSchemaStateSet(['nama' => 'Jumat', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]])
            ->fillForm(['nama' => 'Jumat Baru', 'slot' => [
                ['jenis' => 'apel', 'mulai' => '06:45', 'selesai' => '07:00'],
                ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ]])
            ->call('save')
            ->assertHasNoFormErrors();

        $undo();
        $this->assertSame('Jumat Baru', $pola->fresh()->nama);
        $this->assertSame(2, SlotPolaJam::query()->count());
    }

    public function test_the_copy_action_makes_a_copy_with_the_same_slots(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);

        Livewire::test(ListPolaJams::class)
            ->callAction(TestAction::make('salin')->table($senin))
            ->assertNotified('Pola jam Senin disalin menjadi Salinan Senin');

        $salinan = PolaJam::query()->where('nama', 'Salinan Senin')->sole();
        $this->assertSame(['07:00:00'], $salinan->slot->pluck('mulai')->all());
    }

    public function test_a_refused_copy_shows_the_reason(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        $this->mock(PolaJamService::class)
            ->shouldReceive('salin')
            ->andThrow(ValidationException::withMessages(['nama' => 'Nama ini baru saja dipakai pola jam lain. Periksa daftar, lalu simpan lagi.']));

        Livewire::test(ListPolaJams::class)
            ->callAction(TestAction::make('salin')->table($senin))
            ->assertNotified('Nama ini baru saja dipakai pola jam lain. Periksa daftar, lalu simpan lagi.');

        $this->assertSame(1, PolaJam::query()->count());
    }

    public function test_the_delete_action_removes_the_pattern(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);

        Livewire::test(ListPolaJams::class)
            ->callAction(TestAction::make('hapus')->table($senin))
            ->assertNotified('Pola jam Senin dihapus');

        $this->assertNull($senin->fresh());
        $this->assertSame(0, SlotPolaJam::query()->count());
    }

    /**
     * shield:generate would otherwise overwrite the hand-written
     * PolaJamPolicy.
     */
    public function test_the_resource_is_excluded_from_shield(): void
    {
        $this->assertContains(PolaJamResource::class, config('filament-shield.resources.exclude'));
    }

    public function test_the_list_marks_a_pattern_in_force_as_locked(): void
    {
        $this->actingAs($this->operator);
        $berlaku = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        $terjadwal = $this->pola('Baru', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        $bebas = $this->pola('Cadangan', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $berlaku->getKey()]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2099-01-05', 'pola_jam_id' => $terjadwal->getKey()]);

        Livewire::test(ListPolaJams::class)
            ->assertTableColumnFormattedStateSet('status', 'Terkunci', $berlaku)
            ->assertTableColumnFormattedStateSet('status', 'Bisa diubah', $terjadwal)
            ->assertTableColumnFormattedStateSet('status', 'Bisa diubah', $bebas)
            ->assertActionHidden(TestAction::make('hapus')->table($berlaku))
            ->assertActionHidden(TestAction::make('hapus')->table($terjadwal))
            ->assertActionVisible(TestAction::make('hapus')->table($bebas));
    }

    public function test_a_pattern_used_only_by_special_periods_is_locked_once_one_starts(): void
    {
        $this->actingAs($this->operator);
        $berjalan = $this->pola('Ramadan', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        $terjadwal = $this->pola('Ujian', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        $this->periodeMemakai($berjalan, '2026-11-02');
        $this->periodeMemakai($terjadwal, '2099-02-01');

        Livewire::test(ListPolaJams::class)
            ->assertTableColumnFormattedStateSet('status', 'Terkunci', $berjalan)
            ->assertTableColumnFormattedStateSet('status', 'Bisa diubah', $terjadwal)
            ->assertActionHidden(TestAction::make('hapus')->table($berjalan))
            ->assertActionHidden(TestAction::make('hapus')->table($terjadwal));
    }

    /**
     * The pattern was put to use in another window while this one had the
     * confirmation open: Filament reads the row again before the action
     * runs, finds Hapus hidden, and closes the dialog without a message
     * (the same accepted behaviour as Batalkan on Pengaturan Presensi). The
     * pattern stays; PolaJamService would refuse it anyway.
     */
    public function test_deleting_a_pattern_used_meanwhile_closes_the_dialog_and_keeps_it(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);

        $halaman = Livewire::test(ListPolaJams::class)
            ->mountAction(TestAction::make('hapus')->table($senin));
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2099-01-05', 'pola_jam_id' => $senin->getKey()]);

        $halaman->callMountedAction()
            ->assertActionNotMounted(TestAction::make('hapus')->table($senin))
            ->assertNotNotified('Pola jam Senin dihapus');

        $this->assertNotNull($senin->fresh());
    }

    public function test_a_locked_slot_change_is_shown_on_the_slot_list(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $senin->getKey()]);
        $undo = Repeater::fake();

        Livewire::test(EditPolaJam::class, ['record' => $senin->getRouteKey()])
            ->fillForm(['nama' => 'Senin', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '07:15', 'selesai' => '08:00']]])
            ->call('save')
            ->assertHasFormErrors(['slot']);

        $undo();
        $this->assertSame(['07:00:00'], $senin->fresh()->slot->pluck('mulai')->all());
    }

    public function test_there_is_no_bulk_delete(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(ListPolaJams::class)
            ->assertActionDoesNotExist(TestAction::make('delete')->table()->bulk());
    }

    /**
     * A one-week period from $mulai whose Monday uses $pola, stored directly.
     */
    private function periodeMemakai(PolaJam $pola, string $mulai): void
    {
        $periode = PeriodeKhusus::query()->create(['nama' => 'Periode', 'tanggal_mulai' => $mulai, 'tanggal_selesai' => CarbonImmutable::parse($mulai)->addDays(6)->toDateString()]);

        foreach (Hari::cases() as $hari) {
            HariPeriodeKhusus::query()->create(['periode_khusus_id' => $periode->getKey(), 'hari' => $hari, 'pola_jam_id' => $hari === Hari::Senin ? $pola->getKey() : null]);
        }
    }

    /**
     * @param  list<array{jenis: string, mulai: string, selesai: string}>  $slot
     */
    private function pola(string $nama, array $slot): PolaJam
    {
        return app(PolaJamService::class)->buat($this->operator, ['nama' => $nama, 'slot' => $slot]);
    }
}
