<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Filament\Pages\KelolaPengaturanSekolah;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PengaturanSekolahPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_super_admin_opens_the_settings_page(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(KelolaPengaturanSekolah::getUrl())
            ->assertOk()
            ->assertSeeText('Pengaturan Sekolah');
    }

    public function test_operator_gets_403_on_the_settings_page(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get(KelolaPengaturanSekolah::getUrl())
            ->assertForbidden();
    }

    public function test_operator_with_every_user_permission_still_gets_403(): void
    {
        $operator = User::factory()->operator()->create();
        $operator->givePermissionTo(PeranDanIzinSeeder::USER_PERMISSIONS);

        $this->actingAs($operator)
            ->get(KelolaPengaturanSekolah::getUrl())
            ->assertForbidden();
    }

    public function test_operator_cannot_mount_the_page_to_call_save(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(KelolaPengaturanSekolah::class)->assertForbidden();

        $this->assertSame(0, Activity::query()->count());
    }

    /**
     * Baris kop hanya untuk instansi; nama dan alamat sekolah dicetak
     * otomatis, jadi keterangan isiannya mencegah tercetak dua kali.
     */
    public function test_isian_baris_kop_menjelaskan_nama_dan_alamat_sekolah_dicetak_otomatis(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        Livewire::test(KelolaPengaturanSekolah::class)
            ->assertSeeText('Isi baris instansi di atas nama sekolah, misalnya PEMERINTAH PROVINSI ... dan DINAS PENDIDIKAN .... Nama dan alamat sekolah dicetak otomatis, jangan ditulis di sini.');
    }

    public function test_saving_reloads_the_page_so_the_new_brand_shows(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        Livewire::test(KelolaPengaturanSekolah::class)
            ->fillForm(['nama_sekolah' => 'SMA Negeri 1 Lasalimu'])
            ->call('save')
            ->assertRedirect(KelolaPengaturanSekolah::getUrl());
    }

    public function test_saving_another_field_keeps_the_current_logo(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo-sekolah/logo.png', 'logo');
        $superAdmin = User::factory()->superAdmin()->create();
        app(PengaturanSekolahService::class)->simpan($superAdmin, ['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'logo' => 'logo-sekolah/logo.png']);
        $this->actingAs($superAdmin);

        Livewire::test(KelolaPengaturanSekolah::class)
            ->fillForm(['alamat' => 'Jl. Baru No. 2'])
            ->call('save')
            ->assertHasNoFormErrors();

        Storage::disk('public')->assertExists('logo-sekolah/logo.png');
        app()->forgetInstance(PengaturanSekolah::class);
        $this->assertSame('logo-sekolah/logo.png', app(PengaturanSekolah::class)->logo);
    }

    /**
     * The FileUpload preview is fetched by the browser from this URL; an
     * absolute APP_URL-based URL leaves the field spinning when the site is
     * opened from another address. Uses the real public disk on purpose.
     */
    public function test_logo_preview_url_in_the_form_is_relative(): void
    {
        $path = 'logo-sekolah/test-'.uniqid().'.png';
        Storage::disk('public')->put($path, 'logo');
        $superAdmin = User::factory()->superAdmin()->create();

        try {
            app(PengaturanSekolahService::class)->simpan($superAdmin, ['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'logo' => $path]);
            $this->actingAs($superAdmin);

            $page = Livewire::test(KelolaPengaturanSekolah::class)->instance();
            $logoField = $page->form->getFlatFields(withHidden: true)['logo'];

            $this->assertSame('/storage/'.$path, $logoField->getUploadedFile($path, null)['url'] ?? null);
        } finally {
            Storage::disk('public')->delete($path);
        }
    }

    public function test_tampered_logo_path_is_rejected_and_no_file_is_deleted(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('lain/rahasia.pdf', 'rahasia');
        $this->actingAs(User::factory()->superAdmin()->create());

        Livewire::test(KelolaPengaturanSekolah::class)
            ->set('data.nama_sekolah', 'SMA Negeri 1 Lasalimu')
            ->set('data.logo', ['palsu' => 'lain/rahasia.pdf'])
            ->call('save')
            ->assertHasFormErrors(['logo']);

        app()->forgetInstance(PengaturanSekolah::class);
        $this->assertNull(app(PengaturanSekolah::class)->logo);
        Storage::disk('public')->assertExists('lain/rahasia.pdf');
    }

    public function test_form_menyimpan_pengaturan_cetak_dengan_pilihan_kepala_sekolah_dari_service(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        $hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['gelar_depan' => null, 'gelar_belakang' => null]);
        Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        Livewire::test(KelolaPengaturanSekolah::class)
            ->assertFormFieldExists('kepala_sekolah_ptk_id', fn (Select $field): bool => $field->getOptions() === [$hafida->id => 'Hafida'])
            ->assertFormFieldExists('tempat_tanda_tangan', fn (TextInput $field): bool => $field->getPlaceholder() === 'Nama kota atau kecamatan')
            ->fillForm([
                'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
                'kepala_sekolah_ptk_id' => $hafida->id,
                'tempat_tanda_tangan' => 'Lasalimu',
                'kop_instansi' => [['baris' => 'PEMERINTAH PROVINSI SULAWESI TENGGARA'], ['baris' => 'DINAS PENDIDIKAN DAN KEBUDAYAAN']],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        app()->forgetInstance(PengaturanSekolah::class);
        $pengaturan = app(PengaturanSekolah::class);
        $this->assertSame([$hafida->id, 'Lasalimu', ['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN']], [
            $pengaturan->kepala_sekolah_ptk_id, $pengaturan->tempat_tanda_tangan, $pengaturan->kop_instansi,
        ]);
    }

    public function test_form_menyimpan_pembina_kesiswaan_dari_pilihan_guru_aktif(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        $hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['gelar_depan' => null, 'gelar_belakang' => null]);
        Ptk::factory()->tendik()->for(User::factory()->state(['name' => 'Budi']))->create();

        Livewire::test(KelolaPengaturanSekolah::class)
            ->assertFormFieldExists('pembina_kesiswaan_ptk_id', fn (Select $field): bool => $field->getLabel() === 'Pembina Kesiswaan'
                && $field->getOptions() === [$hafida->id => 'Hafida']
                && ! $field->isRequired())
            ->fillForm(['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'pembina_kesiswaan_ptk_id' => $hafida->id])
            ->call('save')
            ->assertHasNoFormErrors();

        app()->forgetInstance(PengaturanSekolah::class);
        $this->assertSame($hafida->id, app(PengaturanSekolah::class)->pembina_kesiswaan_ptk_id);
    }

    public function test_form_menyimpan_petugas_persuratan_dari_pilihan_ptk_aktif_guru_dan_tendik(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        $hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['gelar_depan' => null, 'gelar_belakang' => null]);
        $budi = Ptk::factory()->tendik()->for(User::factory()->state(['name' => 'Budi']))->create(['gelar_depan' => null, 'gelar_belakang' => null]);

        Livewire::test(KelolaPengaturanSekolah::class)
            ->assertFormFieldExists('petugas_persuratan_ptk_ids', fn (Select $field): bool => $field->getLabel() === 'Petugas Persuratan'
                && $field->isMultiple()
                && $field->getOptions() === [$budi->id => 'Budi', $hafida->id => 'Hafida']
                && ! $field->isRequired())
            ->fillForm(['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'petugas_persuratan_ptk_ids' => [$budi->id, $hafida->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        app()->forgetInstance(PengaturanSekolah::class);
        $this->assertEqualsCanonicalizing([$budi->id, $hafida->id], app(PengaturanSekolah::class)->petugas_persuratan_ptk_ids);
    }

    public function test_kepala_sekolah_tersimpan_yang_pensiun_diberi_peringatan_dan_isian_lain_tetap_tersimpan(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $this->actingAs($superAdmin);
        $hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['gelar_depan' => null, 'gelar_belakang' => null]);
        app(PengaturanSekolahService::class)->simpan($superAdmin, ['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'kepala_sekolah_ptk_id' => $hafida->id]);
        Ptk::query()->whereKey($hafida->id)->update(['status' => StatusPtk::Pensiun->value, 'tanggal_keluar' => '2026-11-30']);
        app()->forgetInstance(PengaturanSekolah::class);

        Livewire::test(KelolaPengaturanSekolah::class)
            ->assertSeeText('Kepala sekolah yang tersimpan sudah tidak aktif. Pilih kepala sekolah baru.')
            ->fillForm(['telepon' => '0402999999'])
            ->call('save')
            ->assertHasNoFormErrors();

        app()->forgetInstance(PengaturanSekolah::class);
        $this->assertSame(['0402999999', $hafida->id], [app(PengaturanSekolah::class)->telepon, app(PengaturanSekolah::class)->kepala_sekolah_ptk_id]);
    }

    public function test_kepala_sekolah_yang_tidak_aktif_lewat_state_form_ditolak(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        $darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        Livewire::test(KelolaPengaturanSekolah::class)
            ->set('data.nama_sekolah', 'SMA Negeri 1 Lasalimu')
            ->set('data.kepala_sekolah_ptk_id', $darto->id)
            ->call('save')
            ->assertHasFormErrors(['kepala_sekolah_ptk_id']);

        app()->forgetInstance(PengaturanSekolah::class);
        $this->assertNull(app(PengaturanSekolah::class)->kepala_sekolah_ptk_id);
    }

    public function test_saving_the_form_stores_the_settings_and_logs_the_change(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        Livewire::test(KelolaPengaturanSekolah::class)
            ->fillForm([
                'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
                'npsn' => '40201234',
                'jenjang' => 'SMA',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        app()->forgetInstance(PengaturanSekolah::class);
        $this->assertSame('SMA Negeri 1 Lasalimu', app(PengaturanSekolah::class)->nama_sekolah);
        $this->assertSame(1, Activity::query()->where('event', 'pengaturan_sekolah_diubah')->count());
    }

    public function test_the_form_shows_and_saves_the_school_time_zone(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        Livewire::test(KelolaPengaturanSekolah::class)
            ->assertFormSet(['zona_waktu' => 'Asia/Makassar'])
            ->fillForm(['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'zona_waktu' => 'Asia/Jayapura'])
            ->call('save')
            ->assertHasNoFormErrors();

        app()->forgetInstance(PengaturanSekolah::class);
        $this->assertSame('Asia/Jayapura', app(PengaturanSekolah::class)->zona_waktu->value);
        $this->assertSame('Asia/Jayapura', config('app.timezone'));
    }

    public function test_form_rejects_an_empty_school_name(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        Livewire::test(KelolaPengaturanSekolah::class)
            ->fillForm(['nama_sekolah' => ''])
            ->call('save')
            ->assertHasFormErrors(['nama_sekolah' => 'required']);

        $this->assertSame(0, Activity::query()->count());
    }

    public function test_form_rejects_an_npsn_that_is_not_eight_digits(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        Livewire::test(KelolaPengaturanSekolah::class)
            ->fillForm(['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'npsn' => '1234567'])
            ->call('save')
            ->assertHasFormErrors(['npsn']);

        $this->assertSame(0, Activity::query()->count());
    }

    public function test_uploaded_logo_is_stored_on_the_public_disk_and_replaces_the_old_one(): void
    {
        Storage::fake('public');
        $superAdmin = User::factory()->superAdmin()->create();
        Storage::disk('public')->put('logo-sekolah/lama.png', 'lama');
        app(PengaturanSekolahService::class)->simpan($superAdmin, ['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'logo' => 'logo-sekolah/lama.png']);
        $this->actingAs($superAdmin);

        // As in the browser: the current logo is removed from the field before
        // a new one is chosen. fillForm() alone would append to the old state.
        Livewire::test(KelolaPengaturanSekolah::class)
            ->set('data.logo', [])
            ->fillForm(['logo' => UploadedFile::fake()->image('logo.png', 200, 200)])
            ->call('save')
            ->assertHasNoFormErrors();

        app()->forgetInstance(PengaturanSekolah::class);
        $logo = app(PengaturanSekolah::class)->logo;
        $this->assertNotSame('logo-sekolah/lama.png', $logo);
        $this->assertStringStartsWith('logo-sekolah/', (string) $logo);
        Storage::disk('public')->assertExists((string) $logo);
        Storage::disk('public')->assertMissing('logo-sekolah/lama.png');
    }

    #[DataProvider('rejectedLogos')]
    public function test_form_rejects_a_logo_that_is_too_large_or_not_allowed(UploadedFile $file): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->superAdmin()->create());

        Livewire::test(KelolaPengaturanSekolah::class)
            ->fillForm(['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'logo' => $file])
            ->call('save')
            ->assertHasFormErrors(['logo']);
    }

    /**
     * @return array<string, array{UploadedFile}>
     */
    public static function rejectedLogos(): array
    {
        return [
            'lebih dari 1 MB' => [UploadedFile::fake()->image('logo.png')->size(1025)],
            'PDF' => [UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')],
            'SVG' => [UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml')],
            'GIF' => [UploadedFile::fake()->image('logo.gif')],
        ];
    }
}
