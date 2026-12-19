<?php

namespace Tests\Feature\Filament\Resources\KodeSurats;

use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Filament\Resources\KodeSurats\KodeSuratResource;
use App\Filament\Resources\KodeSurats\Pages\CreateKodeSurat;
use App\Filament\Resources\KodeSurats\Pages\EditKodeSurat;
use App\Filament\Resources\KodeSurats\Pages\ListKodeSurats;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Daftar Kode Surat di panel admin: operator dan super admin mengelola,
 * semua penulisan lewat KodeSuratService.
 */
class KodeSuratResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_operator_melihat_daftar_dan_isinya(): void
    {
        KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Kurikulum']);
        $this->actingAs(User::factory()->operator()->create())
            ->get(KodeSuratResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Daftar Kode Surat')
            ->assertSee('421.3');
    }

    public function test_akun_tanpa_peran_dan_ptk_petugas_tidak_bisa_membuka_daftar(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(KodeSuratResource::getUrl('index'))
            ->assertForbidden();

        $kode = KodeSurat::factory()->create();
        $this->actingAs(Ptk::factory()->tendik()->create()->user);

        $this->get(KodeSuratResource::getUrl('create'))->assertForbidden();
        $this->get(KodeSuratResource::getUrl('edit', ['record' => $kode]))->assertForbidden();
    }

    public function test_operator_membuat_kode_lewat_formulir(): void
    {
        $operator = User::factory()->operator()->create();
        $this->actingAs($operator);

        Livewire::test(CreateKodeSurat::class)
            ->fillForm(['kode' => '421.3', 'nama' => 'Kurikulum'])
            ->call('create')
            ->assertHasNoFormErrors();

        $kode = KodeSurat::query()->sole();
        $this->assertSame('421.3', $kode->kode);
        $this->assertTrue($kode->aktif);
        $this->assertTrue(Activity::query()->where('event', 'kode_surat_ditambah')->sole()->causer->is($operator));
    }

    public function test_formulir_menampilkan_galat_service_pada_field_kode(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        KodeSurat::factory()->create(['kode' => '421.3']);

        Livewire::test(CreateKodeSurat::class)
            ->fillForm(['kode' => '421.3', 'nama' => 'Lain'])
            ->call('create')
            ->assertHasFormErrors(['kode']);

        Livewire::test(CreateKodeSurat::class)
            ->fillForm(['kode' => '421/3', 'nama' => 'Lain'])
            ->call('create')
            ->assertHasFormErrors(['kode']);

        $this->assertSame(1, KodeSurat::query()->count());
    }

    public function test_operator_mengubah_kode_dan_nama_lewat_formulir(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $kode = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Lama']);

        Livewire::test(EditKodeSurat::class, ['record' => $kode->getKey()])
            ->fillForm(['kode' => '421.4', 'nama' => 'Baru'])
            ->call('save')
            ->assertHasNoFormErrors();

        $kode->refresh();
        $this->assertSame('421.4', $kode->kode);
        $this->assertSame('Baru', $kode->nama);
    }

    public function test_aksi_nonaktifkan_dan_aktifkan_lewat_service(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $kode = KodeSurat::factory()->create();

        Livewire::test(ListKodeSurats::class)
            ->assertActionVisible(TestAction::make('nonaktifkan')->table($kode))
            ->assertActionHidden(TestAction::make('aktifkan')->table($kode))
            ->callAction(TestAction::make('nonaktifkan')->table($kode));

        $this->assertFalse($kode->fresh()->aktif);
        $this->assertSame(1, Activity::query()->where('event', 'kode_surat_dinonaktifkan')->count());

        Livewire::test(ListKodeSurats::class)
            ->assertActionVisible(TestAction::make('aktifkan')->table($kode))
            ->callAction(TestAction::make('aktifkan')->table($kode));

        $this->assertTrue($kode->fresh()->aktif);
    }

    public function test_aksi_hapus_menghapus_lewat_service(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $kode = KodeSurat::factory()->create();

        Livewire::test(ListKodeSurats::class)
            ->callAction(TestAction::make('hapus')->table($kode));

        $this->assertSame(0, KodeSurat::query()->count());
        $this->assertSame(1, Activity::query()->where('event', 'kode_surat_dihapus')->count());
    }

    public function test_daftar_dapat_dicari_menurut_kode_dan_nama_dan_disaring_menurut_status(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $a = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Kurikulum']);
        $b = KodeSurat::factory()->nonaktif()->create(['kode' => '800', 'nama' => 'Kepegawaian']);

        Livewire::test(ListKodeSurats::class)
            ->searchTable('Kepegawaian')
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a])
            ->searchTable('421')
            ->assertCanSeeTableRecords([$a])
            ->assertCanNotSeeTableRecords([$b])
            ->searchTable('')
            ->filterTable('aktif', false)
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a]);
    }

    public function test_menu_berada_di_grup_persuratan(): void
    {
        $this->assertSame('Persuratan', KodeSuratResource::getNavigationGroup());
        $this->assertSame('Daftar Kode Surat', KodeSuratResource::getNavigationLabel());
    }
}
