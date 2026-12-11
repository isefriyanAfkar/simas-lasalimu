<?php

namespace Tests\Feature\Filament\Resources\KartuPresensis;

use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Resources\KartuPresensis\KartuPresensiResource;
use App\Filament\Resources\KartuPresensis\Pages\ListKartuPresensis;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class KartuPresensiResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        $this->petugas = Ptk::factory()->create()->user;
        $this->petugas->assignRole(Peran::PetugasPresensi->value);
    }

    public function test_a_petugas_opens_the_card_list_and_sees_each_holder(): void
    {
        $siswa = Siswa::factory()->create();
        $siswa->user->update(['name' => 'Budi Santoso']);
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->id]);

        $this->actingAs($this->petugas)
            ->get(KartuPresensiResource::getUrl('index'))
            ->assertOk()
            ->assertSeeText('Kartu Presensi');

        Livewire::test(ListKartuPresensis::class)
            ->assertCanSeeTableRecords([$kartu])
            ->assertTableColumnStateSet('pemegang', "Budi Santoso (NIS {$siswa->nis})", $kartu);
    }

    public function test_a_device_account_gets_403(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);

        $this->actingAs($perangkat)
            ->get(KartuPresensiResource::getUrl('index'))
            ->assertForbidden();
    }

    public function test_a_petugas_adds_an_rfid_card_by_tapping_it_on_the_reader(): void
    {
        $this->actingAs($this->petugas);
        $siswa = Siswa::factory()->create();

        Livewire::test(ListKartuPresensis::class)
            ->callAction('tambahRfid', ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'kode' => '0012345678'])
            ->assertHasNoFormErrors();

        $this->assertSame(['0012345678', JenisKartu::Rfid], [KartuPresensi::query()->sole()->kode, KartuPresensi::query()->sole()->jenis]);
    }

    public function test_bacaan_heksadesimal_tampil_sebagai_galat_pada_kolom_kode(): void
    {
        $this->actingAs($this->petugas);

        Livewire::test(ListKartuPresensis::class)
            ->callAction('tambahRfid', ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'kode' => '00BC614E'])
            ->assertHasFormErrors(['kode']);

        $this->assertSame(0, KartuPresensi::query()->count());
    }

    public function test_a_taken_code_shows_on_the_code_field(): void
    {
        $this->actingAs($this->petugas);
        KartuPresensi::factory()->create(['kode' => '0012345678']);

        Livewire::test(ListKartuPresensis::class)
            ->callAction('tambahRfid', ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'kode' => '0012345678'])
            ->assertHasFormErrors(['kode']);

        $this->assertSame(1, KartuPresensi::query()->count());
    }

    public function test_a_petugas_makes_a_qr_card_and_sees_its_image(): void
    {
        $this->actingAs($this->petugas);
        $ptk = Ptk::factory()->create();

        Livewire::test(ListKartuPresensis::class)
            ->callAction('buatQr', ['kelompok' => 'ptk', 'pemegang_id' => $ptk->id])
            ->assertHasNoFormErrors();

        $kartu = KartuPresensi::query()->sole();
        $this->assertSame([JenisKartu::Qr, $ptk->id], [$kartu->jenis, $kartu->ptk_id]);

        Livewire::test(ListKartuPresensis::class)
            ->mountAction(TestAction::make('lihatQr')->table($kartu))
            ->assertMountedActionModalSee($kartu->kode);
    }

    public function test_a_petugas_deactivates_and_replaces_cards(): void
    {
        $this->actingAs($this->petugas);
        $hilang = KartuPresensi::factory()->create();
        $rusak = KartuPresensi::factory()->create();

        Livewire::test(ListKartuPresensis::class)
            ->callAction(TestAction::make('nonaktifkan')->table($hilang), ['alasan' => 'hilang'])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('ganti')->table($rusak), ['alasan' => 'rusak', 'kode' => '0000000999'])
            ->assertHasNoFormErrors();

        $this->assertFalse($hilang->refresh()->aktif());
        $this->assertFalse($rusak->refresh()->aktif());
        $this->assertSame(1, KartuPresensi::query()->where('kode', '0000000999')->whereNull('dinonaktifkan_pada')->count());
    }

    public function test_form_nonaktifkan_dan_ganti_hanya_menawarkan_alasan_manual(): void
    {
        $this->actingAs($this->petugas);
        $kartu = KartuPresensi::factory()->create();
        $manual = ['hilang' => 'Hilang', 'rusak' => 'Rusak', 'lainnya' => 'Lainnya'];

        foreach (['nonaktifkan', 'ganti'] as $aksi) {
            Livewire::test(ListKartuPresensis::class)
                ->mountAction(TestAction::make($aksi)->table($kartu))
                ->assertFormFieldExists('alasan', fn (Select $field): bool => $field->getOptions() === $manual);
        }
    }

    public function test_aksi_ganti_kartu_qr_memperingatkan_stiker_lama_tidak_berlaku(): void
    {
        $this->actingAs($this->petugas);
        $kartu = KartuPresensi::factory()->create(['jenis' => JenisKartu::Qr, 'kode' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);

        Livewire::test(ListKartuPresensis::class)
            ->mountAction(TestAction::make('ganti')->table($kartu))
            ->assertMountedActionModalSee('PERINGATAN: stiker QR lama ikut tidak berlaku. Stiker QR pada kartu fisik harus dicetak ulang dan ditempel kembali.');
    }

    public function test_aksi_ganti_kartu_rfid_tidak_menampilkan_peringatan_stiker(): void
    {
        $this->actingAs($this->petugas);
        $kartu = KartuPresensi::factory()->create();

        Livewire::test(ListKartuPresensis::class)
            ->mountAction(TestAction::make('ganti')->table($kartu))
            ->assertMountedActionModalSee('Tempelkan kartu RFID baru')
            ->assertMountedActionModalDontSee('stiker');
    }

    public function test_membuat_kartu_qr_untuk_orang_yang_sudah_punya_qr_aktif_menjadi_galat_pada_pemegang(): void
    {
        $this->actingAs($this->petugas);
        $kartu = KartuPresensi::factory()->create(['jenis' => JenisKartu::Qr, 'kode' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);

        Livewire::test(ListKartuPresensis::class)
            ->callAction('buatQr', ['kelompok' => 'siswa', 'pemegang_id' => $kartu->siswa_id])
            ->assertHasFormErrors(['pemegang_id']);

        $this->assertSame(1, KartuPresensi::query()->count());
    }

    public function test_actions_on_a_deactivated_card_are_hidden(): void
    {
        $this->actingAs($this->petugas);
        $kartu = KartuPresensi::factory()->nonaktif()->create();

        Livewire::test(ListKartuPresensis::class)
            ->filterTable('aktif', false)
            ->assertCanSeeTableRecords([$kartu])
            ->assertActionHidden(TestAction::make('nonaktifkan')->table($kartu))
            ->assertActionHidden(TestAction::make('ganti')->table($kartu));
    }

    public function test_the_holder_search_finds_active_students_by_name_or_nis(): void
    {
        $this->actingAs($this->petugas);
        $budi = Siswa::factory()->create(['nis' => '2026000777']);
        $budi->user->update(['name' => 'Budi Santoso']);

        Livewire::test(ListKartuPresensis::class)
            ->mountAction('tambahRfid')
            ->fillForm(['kelompok' => 'siswa'])
            ->assertFormFieldExists('pemegang_id', fn ($field): bool => $field->getSearchResults('budi') === [$budi->id => 'Budi Santoso (NIS 2026000777)']
                && $field->getSearchResults('000777') === [$budi->id => 'Budi Santoso (NIS 2026000777)']);
    }
}
