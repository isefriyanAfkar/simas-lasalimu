<?php

namespace Tests\Feature\Filament\Resources\Rombels;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Services\PtkService;
use App\Filament\Resources\Rombels\Pages\EditRombel;
use App\Filament\Resources\Rombels\RelationManagers\WaliKelasRelationManager;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The homeroom teacher on the Rombel page: set, changed with a date and a
 * reason, ended, its history listed, and a warning when the active one is no
 * longer active.
 */
class WaliKelasRelationManagerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private TahunAjaran $tahunAjaran;

    private Rombel $xa;

    private Ptk $hafida;

    private Ptk $darto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();
        $this->operator = User::factory()->operator()->create();
        $this->tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $this->tahunAjaran);
        $this->xa = app(RombelService::class)->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        $this->darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
    }

    public function test_operator_sets_then_changes_the_homeroom_teacher_and_sees_the_history(): void
    {
        $this->actingAs($this->operator);

        $this->relationManager()
            ->assertActionHidden(TestAction::make('ganti')->table())
            ->callAction(TestAction::make('tetapkan')->table(), ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13'])
            ->assertHasNoFormErrors();

        $this->relationManager()
            ->assertActionHidden(TestAction::make('tetapkan')->table())
            ->callAction(TestAction::make('ganti')->table(), ['ptk_id' => $this->darto->id, 'tanggal' => '2026-11-20', 'catatan' => 'Mutasi'])
            ->assertHasNoFormErrors();

        $riwayat = WaliKelas::query()->orderBy('id')->get();
        $this->relationManager()
            ->assertCanSeeTableRecords($riwayat)
            ->assertTableColumnStateSet('guru', 'Hafida', $riwayat[0])
            ->assertTableColumnStateSet('status', 'Selesai 2026-11-20', $riwayat[0])
            ->assertTableColumnStateSet('status', 'Aktif', $riwayat[1]);
    }

    public function test_an_error_is_shown_on_the_field(): void
    {
        $this->actingAs($this->operator);
        $tendik = Ptk::factory()->tendik()->create();

        $this->relationManager()
            ->callAction(TestAction::make('tetapkan')->table(), ['ptk_id' => $tendik->id, 'tanggal_mulai' => '2026-07-13'])
            ->assertHasFormErrors(['ptk_id']);

        $this->assertSame(0, WaliKelas::query()->count());
    }

    public function test_the_active_homeroom_teacher_can_be_ended(): void
    {
        $this->actingAs($this->operator);
        $wali = app(WaliKelasService::class)->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        $this->relationManager()
            ->callAction(TestAction::make('akhiri')->table($wali), ['tanggal_selesai' => '2026-11-25', 'catatan' => 'Cuti'])
            ->assertHasNoFormErrors();

        $this->assertSame('2026-11-25', $wali->fresh()->tanggal_selesai?->toDateString());
    }

    public function test_tanggal_bawaan_ganti_dan_akhiri_adalah_tanggal_sekolah(): void
    {
        $this->actingAs($this->operator);
        $wali = app(WaliKelasService::class)->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        $this->diJamSekolahWita('2026-12-07 06:30:00', fn () => $this->relationManager()
            ->mountAction(TestAction::make('ganti')->table())
            ->assertActionDataSet(['tanggal' => '2026-12-07']));

        $this->diJamSekolahWita('2026-12-07 06:30:00', fn () => $this->relationManager()
            ->mountAction(TestAction::make('akhiri')->table($wali))
            ->assertActionDataSet(['tanggal_selesai' => '2026-12-07']));
    }

    public function test_guru_yang_dinonaktifkan_saat_form_terbuka_memberi_pesan_yang_jelas(): void
    {
        $this->actingAs($this->operator);
        $keluar = ['status' => 'mutasi', 'tanggal_keluar' => '2026-11-26', 'keterangan_keluar' => 'Mutasi'];

        $halaman = $this->relationManager()
            ->mountAction(TestAction::make('tetapkan')->table())
            ->fillForm(['ptk_id' => $this->darto->id, 'tanggal_mulai' => '2026-07-13']);
        app(PtkService::class)->ubahStatus($this->operator, $this->darto, $keluar);
        $halaman->callMountedAction();
        $this->assertSame(['Guru ini baru saja dinonaktifkan. Pilih guru lain.'], $halaman->errors()->get('mountedActions.0.data.ptk_id'));

        app(WaliKelasService::class)->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);
        $baru = Ptk::factory()->for(User::factory()->state(['name' => 'Rina']))->create();
        $halaman = $this->relationManager()
            ->mountAction(TestAction::make('ganti')->table())
            ->fillForm(['ptk_id' => $baru->id, 'tanggal' => '2026-11-26', 'catatan' => 'Mutasi']);
        app(PtkService::class)->ubahStatus($this->operator, $baru, $keluar);
        $halaman->callMountedAction();
        $this->assertSame(['Guru ini baru saja dinonaktifkan. Pilih guru lain.'], $halaman->errors()->get('mountedActions.0.data.ptk_id'));

        $this->assertSame(1, WaliKelas::query()->count());
    }

    public function test_a_homeroom_teacher_who_is_no_longer_active_shows_a_warning(): void
    {
        $this->actingAs($this->operator);
        app(WaliKelasService::class)->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);
        $this->hafida->update(['status' => StatusPtk::Mutasi, 'tanggal_keluar' => '2026-11-25']);

        $this->relationManager()
            ->assertSee('Wali kelas Hafida sudah tidak aktif (status Mutasi). Ganti wali kelasnya.');
    }

    public function test_a_user_without_role_does_not_see_the_homeroom_section(): void
    {
        $this->assertFalse(WaliKelasRelationManager::canViewForRecord($this->xa, EditRombel::class));
        $this->actingAs(User::factory()->create());
        $this->assertFalse(WaliKelasRelationManager::canViewForRecord($this->xa, EditRombel::class));
        $this->actingAs($this->operator);
        $this->assertTrue(WaliKelasRelationManager::canViewForRecord($this->xa, EditRombel::class));
    }

    private function relationManager(): mixed
    {
        return Livewire::test(WaliKelasRelationManager::class, ['ownerRecord' => $this->xa, 'pageClass' => EditRombel::class]);
    }
}
