<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Enums\StatusPersetujuan;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\KonfirmasiKataSandi;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Filament\Guru\Pages\PersetujuanDokumen;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\JenisDokumenPalsu;
use Tests\TestCase;

/**
 * Halaman Persetujuan Dokumen di panel guru (/guru/persetujuan-dokumen),
 * hanya untuk kepala sekolah yang menjabat, dengan jenis dokumen palsu.
 * Hari ini Jumat 18 Desember 2026 pukul 10.00; kata sandi akun uji
 * "password".
 */
class PersetujuanDokumenPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $penyusun;

    private Ptk $hafida;

    private JenisDokumenPalsu $jenis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        Filament::setCurrentPanel('guru');
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', config('app.timezone')));
        config(['app.url' => 'https://simas.sekolah.id']);

        $this->penyusun = User::factory()->create(['name' => 'Siti Penyusun']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['gelar_depan' => 'Dra.', 'nip' => '196501011990031001']);
        $this->jadikanKepalaSekolah($this->hafida);

        $this->jenis = new JenisDokumenPalsu($this->penyusun->id, penontonIds: [$this->hafida->user->id]);
        app(DaftarJenisDokumen::class)->daftarkan($this->jenis);
    }

    public function test_kepala_sekolah_membuka_halaman_dan_melihat_menunya(): void
    {
        $this->actingAs($this->hafida->user)->get('/guru/persetujuan-dokumen')->assertOk()->assertSeeText('Persetujuan Dokumen');
        $this->assertTrue(PersetujuanDokumen::canAccess());
        $this->assertTrue(PersetujuanDokumen::shouldRegisterNavigation());
    }

    public function test_selain_kepala_sekolah_tidak_membuka_halaman_atau_melihat_menu(): void
    {
        $superAdminBerPtk = Ptk::factory()->create()->user;
        $superAdminBerPtk->assignRole('super_admin');
        $operatorBerPtk = Ptk::factory()->create()->user;
        $operatorBerPtk->assignRole('operator');

        foreach ([Ptk::factory()->create()->user, $superAdminBerPtk, $operatorBerPtk, $this->penyusun, User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get('/guru/persetujuan-dokumen')->assertForbidden();
            $this->assertFalse(PersetujuanDokumen::canAccess());
            $this->assertFalse(PersetujuanDokumen::shouldRegisterNavigation());
            Livewire::test(PersetujuanDokumen::class)->assertForbidden();
        }
    }

    public function test_kepala_sekolah_yang_diganti_kehilangan_akses_dan_penggantinya_mendapatkannya(): void
    {
        $baru = Ptk::factory()->for(User::factory()->state(['name' => 'Kepala Baru']))->create();
        $this->jadikanKepalaSekolah($baru);

        $this->actingAs($this->hafida->user)->get('/guru/persetujuan-dokumen')->assertForbidden();
        Livewire::test(PersetujuanDokumen::class)->assertForbidden();
        $this->actingAs($baru->user)->get('/guru/persetujuan-dokumen')->assertOk();
    }

    public function test_lencana_menu_menghitung_dokumen_menunggu_dan_kosong_bila_tidak_ada(): void
    {
        $this->assertNull(PersetujuanDokumen::getNavigationBadge());

        $this->draf(1);
        $this->menunggu(2);
        $this->menunggu(3);
        $this->setujui($this->menunggu(4));

        $this->assertSame('2', PersetujuanDokumen::getNavigationBadge());
    }

    public function test_daftar_bawaan_menunggu_dan_filter_disetujui_memisahkan_dokumen(): void
    {
        $draf = $this->draf(1);
        $menunggu = $this->menunggu(2);
        $disetujui = $this->menunggu(3);
        $this->setujui($disetujui);
        $ditolak = app(DokumenResmiService::class)->tolak($this->hafida->user, $this->menunggu(4), 'Perbaiki');

        $this->halaman()
            ->assertCanSeeTableRecords([$menunggu])
            ->assertCanNotSeeTableRecords([$draf, $disetujui, $ditolak])
            ->filterTable('status', StatusDokumen::Disetujui->value)
            ->assertCanSeeTableRecords([$disetujui])
            ->assertCanNotSeeTableRecords([$menunggu, $draf, $ditolak]);
    }

    public function test_kartu_memuat_jenis_ringkasan_aman_tanggal_diajukan_dan_penyusun(): void
    {
        $this->menunggu(2);

        $this->halaman()
            ->assertSeeText('Jenis uji')
            ->assertSeeText('Judul: Laporan A')
            ->assertSeeText('Diajukan 18 Desember 2026, 10.00 oleh Siti Penyusun');
    }

    public function test_dokumen_yang_isinya_belum_bisa_disusun_menampilkan_alasan_dan_tidak_bisa_disetujui(): void
    {
        $dokumen = $this->menunggu(2);
        $this->jenis->tolakIsi = 'Tanggal pertemuan sudah lewat.';

        $this->halaman()
            ->assertSeeText('Belum bisa disetujui: Tanggal pertemuan sudah lewat.')
            ->assertActionDisabled(TestAction::make('setujui')->table($dokumen));
    }

    public function test_salinan_rusak_pada_dokumen_disetujui_tidak_membuat_halaman_galat_dan_menampilkan_pesan(): void
    {
        $dokumen = $this->menunggu(2);
        $this->setujui($dokumen);
        app(DokumenResmiService::class)->persetujuanSah($dokumen)->forceFill(['salinan' => '{"rusak":true}'])->save();

        $this->halaman()
            ->filterTable('status', StatusDokumen::Disetujui->value)
            ->assertCanSeeTableRecords([$dokumen])
            ->assertSeeText('Salinan dokumen ini tidak dapat diverifikasi. Hubungi admin.')
            ->assertDontSeeText('Belum bisa disetujui');
    }

    public function test_lihat_pdf_membuka_rute_pdf_di_tab_baru(): void
    {
        $dokumen = $this->menunggu(2);

        $this->halaman()
            ->assertActionHasUrl(TestAction::make('lihatPdf')->table($dokumen), route('dokumen.pdf', $dokumen))
            ->assertActionShouldOpenUrlInNewTab(TestAction::make('lihatPdf')->table($dokumen));
    }

    public function test_setujui_tanpa_konfirmasi_yang_berlaku_meminta_kata_sandi(): void
    {
        $dokumen = $this->menunggu(2);

        $this->halaman()
            ->callAction(TestAction::make('setujui')->table($dokumen))
            ->assertHasFormErrors(['kata_sandi']);

        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertNull(app(DokumenResmiService::class)->persetujuanSah($dokumen));
    }

    public function test_kata_sandi_salah_tidak_menyetujui_dan_tidak_menandai_konfirmasi(): void
    {
        $dokumen = $this->menunggu(2);

        $this->halaman()
            ->callAction(TestAction::make('setujui')->table($dokumen), ['kata_sandi' => 'salah'])
            ->assertHasFormErrors(['kata_sandi']);

        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertFalse(app(KonfirmasiKataSandi::class)->masihBerlaku());
    }

    public function test_kata_sandi_benar_menyetujui_dengan_sidik_pratinjau_yang_dibuka(): void
    {
        $dokumen = $this->menunggu(2);
        $this->bukaPdf($dokumen);

        $this->halaman()
            ->callAction(TestAction::make('setujui')->table($dokumen), ['kata_sandi' => 'password'])
            ->assertHasNoFormErrors()
            ->assertNotified('Dokumen disetujui');

        $persetujuan = app(DokumenResmiService::class)->persetujuanSah($dokumen->fresh());

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
        $this->assertNotNull($persetujuan);
        $this->assertSame($this->hafida->id, $persetujuan->penanda_tangan_ptk_id);
        $this->assertSame($this->hafida->user->id, $persetujuan->disetujui_oleh);
    }

    public function test_dalam_15_menit_kata_sandi_tidak_diminta_lagi_dan_sesudahnya_diminta(): void
    {
        $pertama = $this->menunggu(2);
        $kedua = $this->menunggu(3);
        $ketiga = $this->menunggu(4);
        $this->bukaPdf($pertama);
        $this->bukaPdf($kedua);
        $this->bukaPdf($ketiga);

        $halaman = $this->halaman()->callAction(TestAction::make('setujui')->table($pertama), ['kata_sandi' => 'password']);
        $this->assertSame(StatusDokumen::Disetujui, $pertama->fresh()->status);

        $this->travel(14)->minutes();
        $halaman->callAction(TestAction::make('setujui')->table($kedua));
        $this->assertSame(StatusDokumen::Disetujui, $kedua->fresh()->status);

        $this->travel(16)->minutes();
        $halaman->callAction(TestAction::make('setujui')->table($ketiga))->assertHasFormErrors(['kata_sandi']);
        $this->assertSame(StatusDokumen::Menunggu, $ketiga->fresh()->status);
    }

    public function test_konfirmasi_habis_antara_dialog_dibuka_dan_setujui_dikirim_meminta_kata_sandi_tanpa_dihitung_gagal(): void
    {
        $dokumen = $this->menunggu(2);
        $this->bukaPdf($dokumen);
        app(KonfirmasiKataSandi::class)->konfirmasi($this->hafida->user, 'password');
        $kunci = 'konfirmasi-sandi:'.$this->hafida->user->getKey();

        $halaman = $this->halaman()->mountAction(TestAction::make('setujui')->table($dokumen));
        $this->travel(16)->minutes();

        $halaman->callMountedAction()
            ->assertHasFormErrors(['kata_sandi']);

        $this->assertSame('Konfirmasi kata sandi sudah kedaluwarsa. Masukkan kata sandi Anda.', $halaman->errors()->first('mountedActions.0.data.kata_sandi'));
        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertSame(0, RateLimiter::attempts($kunci));

        $halaman->fillForm(['kata_sandi' => 'password'])->callMountedAction()->assertNotified('Dokumen disetujui');

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
    }

    public function test_kata_sandi_kosong_saat_diminta_tidak_dihitung_percobaan_gagal(): void
    {
        $dokumen = $this->menunggu(2);
        $this->bukaPdf($dokumen);

        for ($i = 0; $i < 6; $i++) {
            $this->halaman()
                ->callAction(TestAction::make('setujui')->table($dokumen), ['kata_sandi' => ''])
                ->assertHasFormErrors(['kata_sandi']);
        }

        $this->assertSame(0, RateLimiter::attempts('konfirmasi-sandi:'.$this->hafida->user->getKey()));

        $this->halaman()
            ->callAction(TestAction::make('setujui')->table($dokumen), ['kata_sandi' => 'password'])
            ->assertNotified('Dokumen disetujui');
    }

    public function test_konfirmasi_habis_antara_dialog_cabut_dibuka_dan_dikirim_meminta_kata_sandi_tanpa_dihitung_gagal(): void
    {
        $dokumen = $this->menunggu(2);
        $this->setujui($dokumen);
        app(KonfirmasiKataSandi::class)->konfirmasi($this->hafida->user, 'password');
        $kunci = 'konfirmasi-sandi:'.$this->hafida->user->getKey();

        $halaman = $this->halaman()
            ->filterTable('status', StatusDokumen::Disetujui->value)
            ->mountAction(TestAction::make('cabut')->table($dokumen));
        $this->travel(16)->minutes();

        $halaman->fillForm(['alasan' => 'Keliru'])->callMountedAction()
            ->assertHasFormErrors(['kata_sandi']);

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
        $this->assertSame(0, RateLimiter::attempts($kunci));
    }

    public function test_setujui_tanpa_membuka_pdf_ditolak_dengan_pesan_service(): void
    {
        $dokumen = $this->menunggu(2);

        $this->halaman()
            ->callAction(TestAction::make('setujui')->table($dokumen), ['kata_sandi' => 'password'])
            ->assertNotified('Buka PDF dokumen ini dulu sebelum menyetujui.');

        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertNull(app(DokumenResmiService::class)->persetujuanSah($dokumen));
    }

    public function test_isian_diubah_sesudah_pdf_dibuka_membuat_setujui_ditolak_sampai_pdf_dibuka_lagi(): void
    {
        $dokumen = $this->menunggu(2);
        $this->bukaPdf($dokumen);
        app(DokumenResmiService::class)->ubahIsian($this->penyusun, $dokumen->fresh(), ['judul' => 'Laporan B']);

        $halaman = $this->halaman()
            ->callAction(TestAction::make('setujui')->table($dokumen), ['kata_sandi' => 'password'])
            ->assertNotified('Isi dokumen berubah sejak dibuka. Buka PDF-nya lagi.');

        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertNull(app(DokumenResmiService::class)->persetujuanSah($dokumen));

        $this->bukaPdf($dokumen);
        $halaman->callAction(TestAction::make('setujui')->table($dokumen), ['kata_sandi' => 'password'])->assertNotified('Dokumen disetujui');

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
    }

    public function test_pdf_dokumen_lain_yang_dibuka_tidak_berlaku_untuk_dokumen_yang_disetujui(): void
    {
        $x = $this->menunggu(2);
        $y = $this->menunggu(3);
        $this->bukaPdf($x);

        $this->halaman()
            ->callAction(TestAction::make('setujui')->table($y), ['kata_sandi' => 'password'])
            ->assertNotified('Buka PDF dokumen ini dulu sebelum menyetujui.');

        $this->assertSame(StatusDokumen::Menunggu, $y->fresh()->status);
    }

    public function test_tolak_tanpa_catatan_ditolak_dan_dengan_catatan_menolak_dokumen(): void
    {
        $dokumen = $this->menunggu(2);

        $this->halaman()
            ->callAction(TestAction::make('tolak')->table($dokumen), ['catatan' => ''])
            ->assertHasFormErrors(['catatan' => 'required']);
        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);

        $this->halaman()
            ->callAction(TestAction::make('tolak')->table($dokumen), ['catatan' => 'Nomor surat salah.'])
            ->assertHasNoFormErrors()
            ->assertNotified('Dokumen ditolak');

        $this->assertSame(StatusDokumen::Ditolak, $dokumen->fresh()->status);
        $this->assertSame('Nomor surat salah.', $dokumen->fresh()->catatan_tolak);
    }

    public function test_catatan_hanya_spasi_ditolak_service_pada_kolom_catatan(): void
    {
        $dokumen = $this->menunggu(2);

        $this->halaman()
            ->callAction(TestAction::make('tolak')->table($dokumen), ['catatan' => '   '])
            ->assertHasFormErrors(['catatan']);

        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
    }

    public function test_cabut_tanpa_alasan_ditolak_dan_dengan_alasan_dan_kata_sandi_mencabut(): void
    {
        $dokumen = $this->menunggu(2);
        $this->setujui($dokumen);
        $this->travel(20)->minutes();

        $this->halaman()->filterTable('status', StatusDokumen::Disetujui->value)
            ->callAction(TestAction::make('cabut')->table($dokumen), ['alasan' => '', 'kata_sandi' => 'password'])
            ->assertHasFormErrors(['alasan' => 'required']);
        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);

        $this->halaman()->filterTable('status', StatusDokumen::Disetujui->value)
            ->callAction(TestAction::make('cabut')->table($dokumen), ['alasan' => 'Keliru'])
            ->assertHasFormErrors(['kata_sandi']);
        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);

        $this->halaman()->filterTable('status', StatusDokumen::Disetujui->value)
            ->callAction(TestAction::make('cabut')->table($dokumen), ['alasan' => 'Keliru', 'kata_sandi' => 'password'])
            ->assertHasNoFormErrors()
            ->assertNotified('Dokumen dicabut');

        $this->assertSame(StatusDokumen::Dicabut, $dokumen->fresh()->status);
        $this->assertSame(StatusPersetujuan::Dicabut, $dokumen->persetujuan()->sole()->status);
    }

    public function test_aksi_hanya_tampil_sesuai_status_dokumen(): void
    {
        $menunggu = $this->menunggu(2);
        $disetujui = $this->menunggu(3);
        $this->setujui($disetujui);

        $this->halaman()
            ->assertActionVisible(TestAction::make('setujui')->table($menunggu))
            ->assertActionVisible(TestAction::make('tolak')->table($menunggu))
            ->assertActionHidden(TestAction::make('cabut')->table($menunggu))
            ->filterTable('status', StatusDokumen::Disetujui->value)
            ->assertActionVisible(TestAction::make('cabut')->table($disetujui))
            ->assertActionHidden(TestAction::make('setujui')->table($disetujui))
            ->assertActionHidden(TestAction::make('tolak')->table($disetujui));
    }

    public function test_tidak_ada_aksi_massal(): void
    {
        $tabel = $this->halaman()->instance()->getTable();

        $this->assertSame([], $tabel->getBulkActions());
    }

    private function halaman(): Testable
    {
        $this->actingAs($this->hafida->user);

        return Livewire::test(PersetujuanDokumen::class);
    }

    private function jadikanKepalaSekolah(Ptk $ptk): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $ptk->id;
        $pengaturan->save();
    }

    private function draf(int $sumberId): DokumenResmi
    {
        return app(DokumenResmiService::class)->susun($this->penyusun, 'jenis-uji', $sumberId, ['judul' => 'Laporan A']);
    }

    private function menunggu(int $sumberId): DokumenResmi
    {
        return app(DokumenResmiService::class)->ajukan($this->penyusun, $this->draf($sumberId));
    }

    private function setujui(DokumenResmi $dokumen): void
    {
        $this->bukaPdf($dokumen);
        app(DokumenResmiService::class)->setujui($this->hafida->user, $dokumen);
    }

    /**
     * Kepala sekolah membuka PDF lewat rute dokumen.pdf di sesi yang sama.
     */
    private function bukaPdf(DokumenResmi $dokumen): void
    {
        $this->actingAs($this->hafida->user)->get(route('dokumen.pdf', $dokumen))->assertOk();
    }
}
