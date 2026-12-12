<?php

namespace Tests\Feature\Filament\Resources\AturanPoins;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\KategoriPoin;
use App\Domains\Kesiswaan\Services\AturanPoinService;
use App\Filament\Resources\AturanPoins\AturanPoinResource;
use App\Filament\Resources\AturanPoins\Pages\CreateAturanPoin;
use App\Filament\Resources\AturanPoins\Pages\EditAturanPoin;
use App\Filament\Resources\AturanPoins\Pages\ListAturanPoins;
use Database\Seeders\AturanPoinSeeder;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Layar Aturan Poin di panel admin: operator mengelola bobot, tanpa hapus.
 */
class AturanPoinResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->seed(AturanPoinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    private function aturan(string $kode): AturanPoin
    {
        return AturanPoin::query()->where('kode', $kode)->firstOrFail();
    }

    private function operator(): User
    {
        return User::factory()->operator()->create();
    }

    public function test_operator_and_super_admin_open_the_list(): void
    {
        foreach ([$this->operator(), User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get(AturanPoinResource::getUrl('index'))->assertOk()->assertSee('Aturan Poin');
        }
    }

    #[DataProvider('peranTanpaAkses')]
    public function test_other_roles_cannot_open_the_screens(?string $peran): void
    {
        $akun = User::factory()->create();

        if ($peran !== null) {
            $akun->assignRole($peran);
        }

        $aturan = $this->aturan('I.A.1');
        $this->actingAs($akun);

        $this->get(AturanPoinResource::getUrl('index'))->assertForbidden();
        $this->get(AturanPoinResource::getUrl('create'))->assertForbidden();
        $this->get(AturanPoinResource::getUrl('edit', ['record' => $aturan]))->assertForbidden();
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function peranTanpaAkses(): array
    {
        return ['guru' => ['guru'], 'petugas presensi' => ['petugas_presensi'], 'perangkat presensi' => ['perangkat_presensi'], 'tanpa peran' => [null]];
    }

    public function test_the_list_is_ordered_by_chapter_category_and_rule_order(): void
    {
        $this->actingAs($this->operator());
        // Dibuat paling akhir (id terbesar), tetapi urutannya di akhir sub-bab I.A.
        app(AturanPoinService::class)->buat(['kategori_poin_id' => KategoriPoin::query()->where('kode', 'A')->where('bab', 'I')->firstOrFail()->id, 'kode' => 'I.A.9', 'uraian' => 'Butir baru', 'poin' => 5]);

        $kode = Livewire::test(ListAturanPoins::class)->instance()->getTableRecords()->pluck('kode')->take(10)->all();

        $this->assertSame(['I.A.1', 'I.A.2', 'I.A.3', 'I.A.4', 'I.A.5', 'I.A.6', 'I.A.7', 'I.A.8', 'I.A.9', 'I.B.1'], $kode);
    }

    public function test_the_list_shows_code_description_points_category_secrecy_trigger_and_status(): void
    {
        $this->actingAs($this->operator());
        $rahasia = $this->aturan('I.B.1');
        $pemicu = $this->aturan('II.B.1');

        Livewire::test(ListAturanPoins::class)
            ->assertCanRenderTableColumn('kode')
            ->assertCanRenderTableColumn('uraian')
            ->assertCanRenderTableColumn('poin')
            ->assertCanRenderTableColumn('kategori_label')
            ->assertCanRenderTableColumn('rahasia')
            ->assertCanRenderTableColumn('pemicu_otomatis')
            ->assertCanRenderTableColumn('status')
            ->assertTableColumnStateSet('kode', 'I.B.1', $rahasia)
            ->assertTableColumnStateSet('poin', 20, $rahasia)
            ->assertTableColumnStateSet('kategori_label', 'I.B ROKOK. MINUMAN KERAS DAN NARKOBA', $rahasia)
            ->assertTableColumnStateSet('rahasia', 'Rahasia', $rahasia)
            ->assertTableColumnStateSet('rahasia', null, $this->aturan('I.A.1'))
            ->assertTableColumnStateSet('pemicu_otomatis', 'Alpa', $pemicu)
            ->assertTableColumnStateSet('status', 'Aktif', $rahasia);
    }

    public function test_the_list_filters_by_kind_and_by_chapter(): void
    {
        $this->actingAs($this->operator());
        $pelanggaran = $this->aturan('I.A.1');
        $kerajinan = $this->aturan('II.A.2');
        $prestasi = $this->aturan('P.1');

        Livewire::test(ListAturanPoins::class)
            ->set('tableRecordsPerPage', 'all')
            ->assertCanSeeTableRecords([$pelanggaran, $kerajinan, $prestasi])
            ->filterTable('jenis', 'prestasi')
            ->assertCanSeeTableRecords([$prestasi])
            ->assertCanNotSeeTableRecords([$pelanggaran, $kerajinan])
            ->filterTable('jenis', 'pelanggaran')
            ->assertCanSeeTableRecords([$pelanggaran, $kerajinan])
            ->assertCanNotSeeTableRecords([$prestasi])
            ->filterTable('bab', 'II')
            ->assertCanSeeTableRecords([$kerajinan])
            ->assertCanNotSeeTableRecords([$pelanggaran, $prestasi]);
    }

    public function test_the_list_shows_deactivated_rules_and_can_filter_by_status(): void
    {
        $this->actingAs($this->operator());
        $nonaktif = $this->aturan('I.A.1');
        $nonaktif->update(['dinonaktifkan_pada' => now()]);
        $aktif = $this->aturan('I.A.2');

        Livewire::test(ListAturanPoins::class)
            ->assertCanSeeTableRecords([$aktif, $nonaktif])
            ->assertTableColumnStateSet('status', 'Nonaktif', $nonaktif)
            ->filterTable('status', true)
            ->assertCanSeeTableRecords([$aktif])
            ->assertCanNotSeeTableRecords([$nonaktif]);
    }

    public function test_the_opening_balance_is_shown_but_cannot_be_edited_or_deactivated(): void
    {
        $operator = $this->operator();
        $this->actingAs($operator);
        $saldo = $this->aturan(AturanPoin::KODE_SALDO_AWAL);

        Livewire::test(ListAturanPoins::class)
            ->set('tableRecordsPerPage', 'all')
            ->assertCanSeeTableRecords([$saldo])
            ->assertActionHidden(TestAction::make('edit')->table($saldo))
            ->assertActionHidden(TestAction::make('nonaktifkan')->table($saldo));

        $this->get(AturanPoinResource::getUrl('edit', ['record' => $saldo]))->assertForbidden();
    }

    public function test_a_rule_with_an_automatic_trigger_cannot_be_deactivated_from_the_list(): void
    {
        $this->actingAs($this->operator());

        $list = Livewire::test(ListAturanPoins::class);

        foreach (['II.A.1', 'II.B.1', 'II.B.4'] as $kode) {
            $list->assertActionHidden(TestAction::make('nonaktifkan')->table($this->aturan($kode)));
        }

        $list->assertActionVisible(TestAction::make('edit')->table($this->aturan('II.B.1')));
    }

    public function test_operator_deactivates_and_activates_a_rule(): void
    {
        $this->actingAs($this->operator());
        $aturan = $this->aturan('I.A.1');

        Livewire::test(ListAturanPoins::class)
            ->assertActionHidden(TestAction::make('aktifkan')->table($aturan))
            ->callAction(TestAction::make('nonaktifkan')->table($aturan))
            ->assertNotified('Aturan I.A.1 dinonaktifkan');

        $this->assertFalse($aturan->fresh()->aktif());

        Livewire::test(ListAturanPoins::class)
            ->assertActionHidden(TestAction::make('nonaktifkan')->table($aturan->fresh()))
            ->callAction(TestAction::make('aktifkan')->table($aturan->fresh()))
            ->assertNotified('Aturan I.A.1 diaktifkan');

        $this->assertTrue($aturan->fresh()->aktif());
        $this->assertSame(1, Activity::query()->where('event', 'aturan_dinonaktifkan')->count());
        $this->assertSame(1, Activity::query()->where('event', 'aturan_diaktifkan')->count());
    }

    public function test_there_is_no_delete_action_even_for_super_admin(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        $aturan = $this->aturan('I.A.1');

        Livewire::test(ListAturanPoins::class)
            ->assertActionDoesNotExist(TestAction::make('delete')->table($aturan))
            ->assertActionDoesNotExist(TestAction::make('hapus')->table($aturan))
            ->assertActionDoesNotExist(TestAction::make('delete')->table()->bulk());

        Livewire::test(EditAturanPoin::class, ['record' => $aturan->getRouteKey()])
            ->assertActionDoesNotExist('delete');
    }

    public function test_operator_updates_description_and_points_through_the_form(): void
    {
        $this->actingAs($this->operator());
        $aturan = $this->aturan('I.A.1');

        Livewire::test(EditAturanPoin::class, ['record' => $aturan->getRouteKey()])
            ->assertFormFieldExists('uraian')
            ->assertFormFieldExists('poin')
            ->assertFormFieldDoesNotExist('kode')
            ->assertFormFieldDoesNotExist('kategori_poin_id')
            ->assertFormFieldDoesNotExist('pemicu_otomatis')
            ->fillForm(['uraian' => 'Uraian baru', 'poin' => 12])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['Uraian baru', 12, 'I.A.1'], array_values($aturan->fresh()->only(['uraian', 'poin', 'kode'])));
    }

    public function test_the_edit_form_explains_that_old_records_keep_their_points(): void
    {
        $this->actingAs($this->operator());

        $this->get(AturanPoinResource::getUrl('edit', ['record' => $this->aturan('I.A.1')]))
            ->assertOk()
            ->assertSee('tidak mengubah catatan yang sudah ada')
            ->assertSee('I.A KEPRIBADIAN');
    }

    public function test_points_outside_1_to_100_show_on_the_points_field(): void
    {
        $this->actingAs($this->operator());
        $aturan = $this->aturan('I.A.1');

        foreach ([0, 101] as $poin) {
            Livewire::test(EditAturanPoin::class, ['record' => $aturan->getRouteKey()])
                ->fillForm(['uraian' => 'Uraian', 'poin' => $poin])
                ->call('save')
                ->assertHasFormErrors(['poin']);
        }

        $this->assertSame(10, $aturan->fresh()->poin);
    }

    public function test_operator_creates_a_rule_at_the_end_of_the_category(): void
    {
        $this->actingAs($this->operator());
        $kategori = KategoriPoin::query()->where('kode', 'A')->where('bab', 'I')->firstOrFail();

        Livewire::test(CreateAturanPoin::class)
            ->assertFormFieldDoesNotExist('pemicu_otomatis')
            ->assertFormFieldDoesNotExist('urutan')
            ->fillForm(['kategori_poin_id' => $kategori->id, 'kode' => 'i.a.9', 'uraian' => 'Butir baru', 'poin' => 15])
            ->call('create')
            ->assertHasNoFormErrors();

        $aturan = $this->aturan('I.A.9');
        $this->assertSame([15, 9, null, $kategori->id], [$aturan->poin, $aturan->urutan, $aturan->pemicu_otomatis, $aturan->kategori_poin_id]);
    }

    public function test_the_category_choices_leave_out_the_opening_balance(): void
    {
        $this->actingAs($this->operator());
        $saldo = KategoriPoin::query()->where('kode', KategoriPoin::KODE_SALDO_AWAL)->firstOrFail();
        $prestasi = KategoriPoin::query()->where('kode', KategoriPoin::KODE_PRESTASI)->firstOrFail();

        Livewire::test(CreateAturanPoin::class)
            ->assertFormFieldExists('kategori_poin_id', fn (Select $field): bool => ! array_key_exists($saldo->id, $field->getOptions()) && array_key_exists($prestasi->id, $field->getOptions()))
            ->fillForm(['kategori_poin_id' => $saldo->id, 'kode' => 'X.1', 'uraian' => 'Butir', 'poin' => 5])
            ->call('create')
            ->assertHasFormErrors(['kategori_poin_id']);

        $this->assertSame(0, AturanPoin::query()->where('kode', 'X.1')->count());
    }

    public function test_a_taken_code_shows_on_the_code_field(): void
    {
        $this->actingAs($this->operator());
        $kategori = KategoriPoin::query()->where('kode', 'A')->where('bab', 'I')->firstOrFail();

        Livewire::test(CreateAturanPoin::class)
            ->fillForm(['kategori_poin_id' => $kategori->id, 'kode' => 'I.A.1', 'uraian' => 'Butir', 'poin' => 5])
            ->call('create')
            ->assertHasFormErrors(['kode']);
    }
}
