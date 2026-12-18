<?php

namespace Tests\Feature\Routes;

use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\GambarQr;
use App\Domains\Foundation\Services\SidikDibuka;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\SuratTindakLanjut;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery\MockInterface;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Rute dokumen.pdf untuk jenis surat tindak lanjut yang sebenarnya: hanya
 * BK dan kepala sekolah (super admin dan operator tidak, karena surat
 * memuat nama siswa dan tahap), PDF asli (dompdf), pratinjau DRAF tanpa QR
 * sebelum disetujui, dan QR sesudahnya. Hari ini 26 November 2026.
 */
class DokumenPdfSuratTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private User $bk;

    private User $kepala;

    private DokumenResmi $dokumen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        app()->setLocale('id');
        config(['app.url' => 'https://simas.sekolah.id']);
        $this->aturan('I.A.1')->update(['poin' => 30]);
        $this->bk = $this->akunGuruBk();
        $this->kepala = $this->akunGuru();
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->nama_sekolah = 'SMA Negeri 1 Lasalimu';
        $pengaturan->kepala_sekolah_ptk_id = $this->kepala->ptk->id;
        $pengaturan->tempat_tanda_tangan = 'Lasalimu';
        $pengaturan->save();
        foreach ([PengaturanSekolah::class, PetugasKesiswaan::class, PoinSiswa::class, SuratTindakLanjut::class, CalonKepalaSekolah::class, DokumenResmiService::class] as $kelas) {
            app()->forgetInstance($kelas);
        }

        $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', 'Pemicu');
        $tugas = TindakLanjutPoin::query()->sole();
        $dokumen = app(DokumenResmiService::class)->susun($this->bk, 'surat-tindak-lanjut', $tugas->id, app(SuratTindakLanjut::class)->isianDari($this->bk, ['nomor_surat' => '421/SP/2026']));
        $this->dokumen = app(DokumenResmiService::class)->ajukan($this->bk, $dokumen);
    }

    public function test_bk_dan_kepala_sekolah_membuka_pratinjau_draf_tanpa_qr(): void
    {
        $this->mock(GambarQr::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('png');
        });

        foreach ([$this->bk, $this->kepala] as $akun) {
            $respons = $this->actingAs($akun)->get(route('dokumen.pdf', $this->dokumen));

            $respons->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', (string) $respons->getContent());
            $this->assertStringContainsString('inline', (string) $respons->headers->get('Content-Disposition'));
            $this->assertStringContainsString('no-store', (string) $respons->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $respons->headers->get('Cache-Control'));
        }
    }

    public function test_operator_super_admin_dan_guru_biasa_mendapat_403(): void
    {
        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create(), $this->akunGuru()] as $akun) {
            $this->actingAs($akun)->get(route('dokumen.pdf', $this->dokumen))->assertForbidden();
        }
    }

    public function test_sesudah_disetujui_pdf_dibuat_dengan_qr_verifikasi(): void
    {
        $service = app(DokumenResmiService::class);
        app(SidikDibuka::class)->catat($this->dokumen, $service->pratinjau($this->dokumen)->sidik);
        $persetujuan = $service->setujui($this->kepala, $this->dokumen);
        $this->mock(GambarQr::class, function (MockInterface $mock) use ($persetujuan): void {
            $mock->shouldReceive('png')->once()->with("https://simas.sekolah.id/verifikasi/{$persetujuan->kode_verifikasi}")->andReturn(app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/x'));
        });

        $this->actingAs($this->bk)->get(route('dokumen.pdf', $this->dokumen))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
