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
            ->assertHasFormErrors(["slot.{$kunci[1]}.mulai" => 'Bertabrakan dengan Upacara 07.00–08.00. Mulailah paling cepat 08.00.'])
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
            ->mountAction(TestAction::make('salin')->table($senin))
            ->assertMountedActionModalDontSee('belum disimpan')
            ->callMountedAction()
            ->assertNotified('Pola jam Senin disalin menjadi Salinan Senin');

        $salinan = PolaJam::query()->where('nama', 'Salinan Senin')->sole();
        $this->assertSame(['07:00:00'], $salinan->slot->pluck('mulai')->all());
    }

    public function test_a_refused_copy_shows_the_reason(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        $layanan = $this->mock(PolaJamService::class);
        $layanan->shouldReceive('terkunci')->andReturnFalse();
        $layanan->shouldReceive('dipakai')->andReturnFalse();
        $layanan->shouldReceive('salin')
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

    /**
     * A pattern in force: its lesson hours are locked in the form, with the
     * reason and the way out, Susun cepat and Tambah jam are gone, and the
     * name can still be changed.
     */
    public function test_a_locked_pattern_locks_its_lesson_hours_in_the_form_and_keeps_the_name_editable(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $senin->getKey()]);

        Livewire::test(EditPolaJam::class, ['record' => $senin->getRouteKey()])
            ->assertSeeText(PolaJamService::PESAN_TERKUNCI)
            ->assertFormFieldDisabled('slot')
            ->assertActionDoesNotExist(TestAction::make('susunCepat')->schemaComponent('slot'))
            ->assertActionHidden(TestAction::make('add')->schemaComponent('slot'))
            ->assertDontSeeText(['Susun cepat', 'Tambah jam'])
            ->set('data.nama', 'Senin Upacara')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Senin Upacara', $senin->fresh()->nama);
        $this->assertSame(['07:00:00'], $senin->fresh()->slot->pluck('mulai')->all());
    }

    /**
     * Jalan keluar ada di keterangan kunci itu sendiri: Salin membuat
     * salinan lewat PolaJamService lalu membuka salinannya.
     */
    public function test_the_lock_notice_offers_salin_which_opens_the_copy(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $senin->getKey()]);

        $halaman = Livewire::test(EditPolaJam::class, ['record' => $senin->getRouteKey()])
            ->assertActionVisible(TestAction::make('salin')->schemaComponent('terkunci'))
            ->mountAction(TestAction::make('salin')->schemaComponent('terkunci'))
            ->assertMountedActionModalSee('Perubahan yang belum disimpan di halaman ini tidak ikut disalin.')
            ->callMountedAction()
            ->assertNotified('Pola jam Senin disalin menjadi Salinan Senin');

        $salinan = PolaJam::query()->where('nama', 'Salinan Senin')->sole();
        $halaman->assertRedirect(PolaJamResource::getUrl('edit', ['record' => $salinan]));
        $this->assertSame(['07:00:00'], $salinan->slot->pluck('mulai')->all());
    }

    public function test_salin_in_the_lock_notice_needs_permission_to_create(): void
    {
        $penyunting = User::factory()->create();
        $penyunting->givePermissionTo(['ViewAny:PolaJam', 'View:PolaJam', 'Update:PolaJam']);
        $this->actingAs($penyunting);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $senin->getKey()]);

        Livewire::test(EditPolaJam::class, ['record' => $senin->getRouteKey()])
            ->assertSeeText(PolaJamService::PESAN_TERKUNCI)
            ->assertActionHidden(TestAction::make('salin')->schemaComponent('terkunci'));
    }

    public function test_tambah_jam_after_a_full_day_adds_a_row_without_times(): void
    {
        $this->actingAs($this->operator);

        $halaman = Livewire::test(CreatePolaJam::class);
        $pertama = array_key_first($halaman->get('data.slot'));
        $halaman->set("data.slot.{$pertama}", ['jenis' => 'pelajaran', 'mulai' => '23:14', 'selesai' => '23:59'])
            ->callAction(TestAction::make('add')->schemaComponent('slot'))
            ->assertSeeText('Jam baru');

        $baris = $halaman->get('data.slot');
        $this->assertSame(['jenis' => 'pelajaran', 'mulai' => null, 'selesai' => null], $baris[array_key_last($baris)]);
    }

    public function test_a_pattern_that_can_change_shows_no_lock_notice(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);

        Livewire::test(EditPolaJam::class, ['record' => $senin->getRouteKey()])
            ->assertDontSeeText(PolaJamService::PESAN_TERKUNCI)
            ->assertFormFieldEnabled('slot')
            ->assertActionVisible(TestAction::make('susunCepat')->schemaComponent('slot'));
    }

    public function test_the_form_speaks_of_lesson_hours(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(CreatePolaJam::class)
            ->assertSeeText(['Susunan jam', 'Tambah jam', 'Susun cepat'])
            ->assertDontSeeText('Slot');
    }

    public function test_a_new_form_starts_with_a_lesson_from_seven_and_tambah_jam_continues_after_the_last(): void
    {
        $this->actingAs($this->operator);

        $halaman = Livewire::test(CreatePolaJam::class);
        $this->assertSame([['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']], array_values($halaman->get('data.slot')));

        $pertama = array_key_first($halaman->get('data.slot'));
        $halaman->set("data.slot.{$pertama}", ['jenis' => 'upacara', 'mulai' => '07:00', 'selesai' => '08:00'])
            ->callAction(TestAction::make('add')->schemaComponent('slot'));

        $baris = $halaman->get('data.slot');
        $this->assertCount(2, $baris);
        $this->assertDoesNotMatchRegularExpression('/^\d+$/', (string) array_key_last($baris));
        $this->assertSame(['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'], $baris[array_key_last($baris)]);
    }

    public function test_each_row_is_titled_with_its_lesson_number_or_kind_and_its_time(): void
    {
        $this->actingAs($this->operator);
        $pola = $this->pola('Senin', [
            ['jenis' => 'upacara', 'mulai' => '07:00', 'selesai' => '08:00'],
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'],
            ['jenis' => 'istirahat', 'mulai' => '08:45', 'selesai' => '09:00'],
            ['jenis' => 'pelajaran', 'mulai' => '09:00', 'selesai' => '09:45'],
        ]);

        Livewire::test(EditPolaJam::class, ['record' => $pola->getRouteKey()])
            ->assertSeeText(['Upacara · 07.00–08.00', 'Jam ke-1 · 08.00–08.45', 'Istirahat · 08.45–09.00', 'Jam ke-2 · 09.00–09.45']);
    }

    /**
     * The lesson number follows the start time, not the order of the rows;
     * a row without its times is "Jam baru".
     */
    public function test_the_lesson_number_in_the_title_follows_the_start_time(): void
    {
        $this->actingAs($this->operator);

        $halaman = Livewire::test(CreatePolaJam::class);
        $pertama = array_key_first($halaman->get('data.slot'));
        $halaman->set("data.slot.{$pertama}", ['jenis' => 'pelajaran', 'mulai' => '08:45', 'selesai' => '09:30'])
            ->callAction(TestAction::make('add')->schemaComponent('slot'));
        $kedua = array_key_last($halaman->get('data.slot'));
        $halaman->set("data.slot.{$kedua}", ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'])
            ->callAction(TestAction::make('add')->schemaComponent('slot'));
        $ketiga = array_key_last($halaman->get('data.slot'));

        $halaman->set("data.slot.{$ketiga}.mulai", null)
            ->assertSeeText(['Jam ke-1 · 08.00–08.45', 'Jam ke-2 · 08.45–09.30', 'Jam baru']);
    }

    public function test_susun_cepat_replaces_the_rows_and_they_are_saved_with_the_form(): void
    {
        $this->actingAs($this->operator);

        $halaman = Livewire::test(CreatePolaJam::class)
            ->set('data.nama', 'Reguler')
            ->callAction(TestAction::make('susunCepat')->schemaComponent('slot'), data: [
                'mulai' => '07:00', 'pembuka' => 'apel', 'lama_pembuka' => 15, 'jumlah_jam' => 8, 'lama_pelajaran' => 45,
                'istirahat' => [['sesudah_jam' => 4, 'lama' => 15]], 'penutup' => 'apel', 'lama_penutup' => 15,
            ])
            ->assertHasNoFormErrors();

        $baris = $halaman->get('data.slot');
        $this->assertCount(11, $baris);
        $this->assertDoesNotMatchRegularExpression('/^\d+$/', (string) array_key_first($baris));
        $this->assertSame(['jenis' => 'apel', 'mulai' => '07:00', 'selesai' => '07:15'], $baris[array_key_first($baris)]);
        $this->assertSame(['jenis' => 'istirahat', 'mulai' => '10:15', 'selesai' => '10:30'], array_values($baris)[5]);
        $this->assertSame(['jenis' => 'apel', 'mulai' => '13:30', 'selesai' => '13:45'], $baris[array_key_last($baris)]);
        $this->assertSame(0, PolaJam::query()->count());

        $halaman->call('create')->assertHasNoFormErrors();

        $this->assertSame(11, PolaJam::query()->where('nama', 'Reguler')->sole()->slot()->count());
    }

    public function test_susun_cepat_opens_with_the_answers_read_from_the_current_rows_and_warns_they_will_be_replaced(): void
    {
        $this->actingAs($this->operator);
        $pola = $this->pola('Jumat', [
            ['jenis' => 'apel', 'mulai' => '06:45', 'selesai' => '07:00'],
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'istirahat', 'mulai' => '08:30', 'selesai' => '08:45'],
            ['jenis' => 'pelajaran', 'mulai' => '08:45', 'selesai' => '09:30'],
        ]);

        Livewire::test(EditPolaJam::class, ['record' => $pola->getRouteKey()])
            ->mountAction(TestAction::make('susunCepat')->schemaComponent('slot'))
            ->assertSchemaStateSet(function (array $state): array {
                $this->assertEquals([['sesudah_jam' => 2, 'lama' => 15]], array_values($state['istirahat']));

                return ['mulai' => '06:45', 'pembuka' => 'apel', 'lama_pembuka' => 15, 'jumlah_jam' => 3, 'lama_pelajaran' => 45, 'penutup' => 'tidak_ada'];
            })
            ->assertMountedActionModalSee('Susunan jam yang sekarang (5 baris) akan diganti. Perubahan baru tersimpan setelah Anda menekan Simpan.')
            ->assertMountedActionModalDontSee('tidak bisa dibaca otomatis');
    }

    public function test_susun_cepat_uses_the_defaults_and_says_so_when_the_rows_cannot_be_read(): void
    {
        $this->actingAs($this->operator);
        $pola = $this->pola('Jeda', [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'],
        ]);

        Livewire::test(EditPolaJam::class, ['record' => $pola->getRouteKey()])
            ->mountAction(TestAction::make('susunCepat')->schemaComponent('slot'))
            ->assertSchemaStateSet(function (array $state): array {
                $this->assertEquals([['sesudah_jam' => 4, 'lama' => 15]], array_values($state['istirahat']));

                return ['mulai' => '07:00', 'pembuka' => 'tidak_ada', 'jumlah_jam' => 8, 'lama_pelajaran' => 45, 'penutup' => 'tidak_ada'];
            })
            ->assertMountedActionModalSee('Susunan yang sekarang tidak bisa dibaca otomatis; isian memakai nilai bawaan.');
    }

    /**
     * The break repeater in the modal keys its items by uuid too: the
     * error goes to that item's field, and the rows stay as they were.
     */
    public function test_a_wrong_answer_in_susun_cepat_shows_on_its_field_and_changes_no_row(): void
    {
        $this->actingAs($this->operator);
        $pola = $this->pola('Pendek', [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'istirahat', 'mulai' => '08:30', 'selesai' => '08:45'],
            ['jenis' => 'pelajaran', 'mulai' => '08:45', 'selesai' => '09:30'],
        ]);

        $halaman = Livewire::test(EditPolaJam::class, ['record' => $pola->getRouteKey()])
            ->mountAction(TestAction::make('susunCepat')->schemaComponent('slot'));
        $sebelum = $halaman->get('data.slot');
        $istirahat = $halaman->get('mountedActions.0.data.istirahat');
        $this->assertCount(1, $istirahat);
        $kunci = array_key_first($istirahat);
        $this->assertDoesNotMatchRegularExpression('/^\d+$/', (string) $kunci);

        $halaman->set("mountedActions.0.data.istirahat.{$kunci}.sesudah_jam", 3)
            ->callMountedAction()
            ->assertHasFormErrors(["istirahat.{$kunci}.sesudah_jam" => 'Istirahat harus di antara dua jam pelajaran. Pilih jam ke-1 sampai ke-2.']);

        $this->assertSame($sebelum, $halaman->get('data.slot'));
    }

    public function test_an_empty_list_explains_the_first_step(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(ListPolaJams::class)
            ->assertSeeText(['Belum ada pola jam', 'Buat pola pertama, misalnya Senin, lalu atur jadwalnya di Jadwal Jam Pelajaran.']);
    }

    public function test_the_delete_confirmation_states_the_consequence(): void
    {
        $this->actingAs($this->operator);
        $senin = $this->pola('Senin', [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]);

        Livewire::test(ListPolaJams::class)
            ->mountAction(TestAction::make('hapus')->table($senin))
            ->assertMountedActionModalSee('Pola jam Senin dihapus dan tidak bisa dikembalikan.');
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
