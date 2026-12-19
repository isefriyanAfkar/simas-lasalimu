<?php

namespace Tests\Feature\Routes;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\GambarQr;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\SuratKeluarService;
use App\Filament\Guru\Pages\PersetujuanDokumen;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Support\MenyiapkanSuratKeluar;
use Tests\TestCase;

/**
 * Rute dokumen.pdf untuk jenis surat keluar umum yang sebenarnya: hanya
 * Petugas Persuratan dan kepala sekolah yang menjabat (operator dan super
 * admin tidak, kecuali ia sendiri petugas), pratinjau DRAF tanpa QR
 * sebelum disetujui, dan QR sesudahnya. Hari ini 15 Januari 2026.
 */
class DokumenPdfSuratKeluarTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MenyiapkanSuratKeluar;

    private SuratKeluar $surat;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('id');
        $this->siapkanSuratKeluar();
        $this->surat = app(SuratKeluarService::class)->susun($this->petugas, $this->isianSurat());
    }

    public function test_petugas_dan_kepala_sekolah_membuka_pratinjau_draf_tanpa_qr(): void
    {
        $this->mock(GambarQr::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('png');
        });

        foreach ([$this->petugas, $this->kepala->user] as $akun) {
            $respons = $this->actingAs($akun)->get(route('dokumen.pdf', $this->dokumenDari($this->surat)));

            $respons->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', (string) $respons->getContent());
            $this->assertStringContainsString('surat-keluar-draf.pdf', (string) $respons->headers->get('Content-Disposition'));
            $this->assertStringContainsString('no-store', (string) $respons->headers->get('Cache-Control'));
        }
    }

    public function test_operator_super_admin_dan_pegawai_biasa_ditolak_di_semua_status(): void
    {
        $akunDitolak = [
            'operator' => User::factory()->operator()->create(),
            'super admin' => User::factory()->superAdmin()->create(),
            'guru biasa' => Ptk::factory()->create()->user,
            'tendik bukan petugas' => Ptk::factory()->tendik()->create()->user,
        ];

        $dokumen = $this->dokumenDari($this->surat);
        $this->tolakSemua($akunDitolak, $dokumen, 'draf');

        $diajukan = app(SuratKeluarService::class)->ajukan($this->petugas, $this->surat);
        $this->tolakSemua($akunDitolak, $this->dokumenDari($diajukan), 'menunggu');

        $this->setujuiSebagaiKepala($diajukan);
        $this->tolakSemua($akunDitolak, $this->dokumenDari($diajukan), 'disetujui');
    }

    public function test_operator_yang_juga_petugas_boleh_membuka_pdf(): void
    {
        $operator = User::factory()->operator()->create();
        $ptk = Ptk::factory()->tendik()->create(['user_id' => $operator->id]);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->petugas_persuratan_ptk_ids = [(int) $this->ptkPetugas->id, (int) $ptk->id];
        $pengaturan->save();
        $this->lupakanInstanceSuratKeluar();

        $this->actingAs($operator->refresh())->get(route('dokumen.pdf', $this->dokumenDari($this->surat)))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_kepala_sekolah_membuka_pdf_menunggu_dari_halaman_persetujuan_dokumen(): void
    {
        $diajukan = app(SuratKeluarService::class)->ajukan($this->petugas, $this->surat);
        $dokumen = $this->dokumenDari($diajukan);
        Filament::setCurrentPanel('guru');

        $this->actingAs($this->kepala->user);
        Livewire::test(PersetujuanDokumen::class)
            ->assertCanSeeTableRecords([$dokumen])
            ->assertActionHasUrl(TestAction::make('lihatPdf')->table($dokumen), route('dokumen.pdf', $dokumen))
            ->assertActionShouldOpenUrlInNewTab(TestAction::make('lihatPdf')->table($dokumen));

        $respons = $this->actingAs($this->kepala->user)->get(route('dokumen.pdf', $dokumen));

        $respons->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $respons->getContent());
        $this->assertTrue(app(DokumenResmiService::class)->catatSidikDibuka($this->kepala->user, $dokumen, app(DokumenResmiService::class)->pratinjau($dokumen)->sidik));
    }

    public function test_sesudah_disetujui_pdf_dibuat_dengan_qr_verifikasi_dan_nama_file_bernomor(): void
    {
        $diajukan = app(SuratKeluarService::class)->ajukan($this->petugas, $this->surat);
        $this->setujuiSebagaiKepala($diajukan);
        $dokumen = $this->dokumenDari($diajukan);
        $persetujuan = app(DokumenResmiService::class)->persetujuanSah($dokumen);
        $this->mock(GambarQr::class, function (MockInterface $mock) use ($persetujuan): void {
            $mock->shouldReceive('png')->once()->with("https://simas.sekolah.id/verifikasi/{$persetujuan->kode_verifikasi}")->andReturn((new GambarQr)->png('https://simas.sekolah.id/verifikasi/x'));
        });

        $respons = $this->actingAs($this->petugas)->get(route('dokumen.pdf', $dokumen));

        $respons->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('surat-keluar-421.3-001-I-2026.pdf', (string) $respons->headers->get('Content-Disposition'));
    }

    /**
     * @param  array<string, User>  $akun
     */
    private function tolakSemua(array $akun, mixed $dokumen, string $status): void
    {
        foreach ($akun as $nama => $pengguna) {
            $this->actingAs($pengguna)->get(route('dokumen.pdf', $dokumen))->assertForbidden("{$nama} seharusnya ditolak untuk surat berstatus {$status}");
        }
    }
}
