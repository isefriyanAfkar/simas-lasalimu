<?php

namespace Tests\Feature\Routes;

use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\GambarQr;
use App\Domains\Foundation\Services\SidikDibuka;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery\MockInterface;
use Tests\Support\JenisDokumenPalsu;
use Tests\TestCase;

/**
 * Rute dokumen.pdf (GET /dokumen/{dokumenResmi}/pdf) dengan jenis palsu:
 * hanya akun yang masuk dan boleh melihat menurut jenisnya; sebelum
 * disetujui (draf, menunggu, ditolak, dicabut) selalu pratinjau DRAF tanpa
 * QR dengan kepala sekolah yang menjabat; sesudah disetujui dari salinan
 * beku dengan QR kode verifikasinya; header tidak boleh di-cache.
 */
class DokumenPdfTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $penyusun;

    private Ptk $hafida;

    private JenisDokumenPalsu $jenis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', config('app.timezone')));
        config(['app.url' => 'https://simas.sekolah.id']);

        $this->penyusun = User::factory()->create(['name' => 'Penyusun']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd., Gr.', 'nip' => '196501011990031001']);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $this->hafida->id;
        $pengaturan->save();

        $this->jenis = new JenisDokumenPalsu($this->penyusun->id, penontonIds: [$this->hafida->user->id]);
        app(DaftarJenisDokumen::class)->daftarkan($this->jenis);
    }

    public function test_tamu_diarahkan_ke_halaman_masuk(): void
    {
        $dokumen = $this->menunggu();

        $this->get(route('dokumen.pdf', $dokumen))->assertRedirect('/admin/login');
    }

    public function test_yang_tidak_boleh_melihat_menurut_jenisnya_mendapat_403(): void
    {
        $dokumen = $this->menunggu();

        $this->actingAs(User::factory()->create())->get(route('dokumen.pdf', $dokumen))->assertForbidden();
        $this->actingAs(User::factory()->operator()->create())->get(route('dokumen.pdf', $dokumen))->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create())->get(route('dokumen.pdf', $dokumen))->assertForbidden();
    }

    public function test_akun_nonaktif_mendapat_403_walau_boleh_melihat(): void
    {
        $dokumen = $this->menunggu();
        $this->penyusun->forceFill(['status_aktif' => false])->save();

        $this->actingAs($this->penyusun)->get(route('dokumen.pdf', $dokumen))->assertForbidden();
    }

    public function test_dokumen_yang_tidak_ada_mendapat_404(): void
    {
        $this->actingAs($this->penyusun)->get('/dokumen/999999/pdf')->assertNotFound();
    }

    public function test_pdf_inline_dengan_nama_file_dan_tanpa_cache(): void
    {
        $dokumen = $this->menunggu();

        $respons = $this->actingAs($this->penyusun)->get(route('dokumen.pdf', $dokumen));

        $respons->assertOk();
        $respons->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('inline', (string) $respons->headers->get('Content-Disposition'));
        $this->assertStringContainsString('draf-uji.pdf', (string) $respons->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $respons->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $respons->headers->get('Cache-Control'));
    }

    public function test_sebelum_disetujui_selalu_pratinjau_draf_tanpa_qr_dengan_kepala_sekolah_yang_menjabat(): void
    {
        $this->mock(GambarQr::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('png');
        });
        $draf = $this->draf(1);
        $menunggu = $this->menunggu(2);
        $ditolak = $this->service()->tolak($this->hafida->user, $this->menunggu(3), 'Perbaiki.');
        $dicabut = $this->service()->cabut($this->hafida->user, $this->disetujui(4), 'Keliru.');

        foreach ([$draf, $menunggu, $ditolak, $dicabut] as $dokumen) {
            $isi = (string) $this->actingAs($this->penyusun)->get(route('dokumen.pdf', $dokumen))->assertOk()->getContent();

            $this->assertStringContainsString('draf=1', $isi, "Status {$dokumen->status->value}");
            $this->assertStringContainsString('qr=tanpa', $isi, "Status {$dokumen->status->value}");
            $this->assertStringContainsString('penanda=Dra. Hafida, S.Pd., Gr.', $isi, "Status {$dokumen->status->value}");
        }
    }

    public function test_sesudah_disetujui_dari_salinan_beku_dengan_qr_kode_verifikasi(): void
    {
        $dokumen = $this->disetujui(5);
        $kode = $this->service()->persetujuanSah($dokumen)->kode_verifikasi;
        $this->mock(GambarQr::class, function (MockInterface $mock) use ($kode): void {
            $mock->shouldReceive('png')->once()->with("https://simas.sekolah.id/verifikasi/{$kode}")->andReturn('data:image/png;base64,QRPALSU');
        });
        $this->jenis->dataSumber = ['nama' => 'Nama Baru'];

        $isi = (string) $this->actingAs($this->penyusun)->get(route('dokumen.pdf', $dokumen))->assertOk()->getContent();

        $this->assertStringContainsString('draf=0', $isi);
        $this->assertStringContainsString('qr=data:image/png;base64,QRPALSU', $isi);
        $this->assertStringContainsString('nama=Budi', $isi);
        $this->assertStringNotContainsString('Nama Baru', $isi);
    }

    public function test_kepala_sekolah_membuka_pratinjau_menunggu_mencatat_sidik_pratinjau_itu_di_sesi(): void
    {
        $dokumen = $this->menunggu(2);

        $this->actingAs($this->hafida->user)->get(route('dokumen.pdf', $dokumen))->assertOk();

        $this->assertSame($this->service()->pratinjau($dokumen)->sidik, app(SidikDibuka::class)->ambil($dokumen));
    }

    public function test_sidik_yang_dicatat_mengikuti_isi_pratinjau_pada_permintaan_itu(): void
    {
        $dokumen = $this->menunggu(2);
        $this->actingAs($this->hafida->user)->get(route('dokumen.pdf', $dokumen))->assertOk();
        $sidikLama = app(SidikDibuka::class)->ambil($dokumen);

        $this->service()->ubahIsian($this->penyusun, $dokumen->fresh(), ['judul' => 'Laporan B']);

        $this->assertNotSame($this->service()->pratinjau($dokumen->fresh())->sidik, $sidikLama);
        $this->actingAs($this->hafida->user)->get(route('dokumen.pdf', $dokumen))->assertOk();
        $this->assertSame($this->service()->pratinjau($dokumen->fresh())->sidik, app(SidikDibuka::class)->ambil($dokumen));
    }

    public function test_pengguna_selain_kepala_sekolah_yang_membuka_pdf_tidak_mencatat_sidik(): void
    {
        $dokumen = $this->menunggu(2);

        $this->actingAs($this->penyusun)->get(route('dokumen.pdf', $dokumen))->assertOk();

        $this->assertNull(app(SidikDibuka::class)->ambil($dokumen));
    }

    public function test_kepala_sekolah_yang_sudah_diganti_tidak_mencatat_sidik(): void
    {
        $dokumen = $this->menunggu(2);
        $baru = Ptk::factory()->for(User::factory()->state(['name' => 'Kepala Baru']))->create();
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $baru->id;
        $pengaturan->save();

        $this->actingAs($this->hafida->user)->get(route('dokumen.pdf', $dokumen));

        $this->assertNull(app(SidikDibuka::class)->ambil($dokumen));
    }

    public function test_membuka_pdf_dokumen_disetujui_tidak_mencatat_sidik_pratinjau(): void
    {
        $dokumen = $this->disetujui(5);
        app(SidikDibuka::class)->lupakan($dokumen);

        $this->actingAs($this->hafida->user)->get(route('dokumen.pdf', $dokumen))->assertOk();

        $this->assertNull(app(SidikDibuka::class)->ambil($dokumen));
    }

    public function test_dokumen_yang_belum_bisa_disusun_isinya_mendapat_422_dengan_pesan(): void
    {
        $dokumen = $this->menunggu(6);
        $this->jenis->tolakIsi = 'Sumber tidak lagi bisa disusun.';

        $this->actingAs($this->penyusun)->get(route('dokumen.pdf', $dokumen))->assertStatus(422);
    }

    public function test_salinan_rusak_pada_dokumen_disetujui_mendapat_409_dengan_pesan_indonesia(): void
    {
        $dokumen = $this->disetujui(5);
        $this->service()->persetujuanSah($dokumen)->forceFill(['salinan' => '{"rusak":true}'])->save();

        $this->actingAs($this->penyusun)
            ->get(route('dokumen.pdf', $dokumen))
            ->assertStatus(409)
            ->assertSee('Salinan dokumen ini tidak dapat diverifikasi. Hubungi admin.');
    }

    private function service(): DokumenResmiService
    {
        return app(DokumenResmiService::class);
    }

    private function draf(int $sumberId = 7): DokumenResmi
    {
        return $this->service()->susun($this->penyusun, 'jenis-uji', $sumberId, ['judul' => 'Laporan A']);
    }

    private function menunggu(int $sumberId = 7): DokumenResmi
    {
        return $this->service()->ajukan($this->penyusun, $this->draf($sumberId));
    }

    private function disetujui(int $sumberId = 7): DokumenResmi
    {
        $dokumen = $this->menunggu($sumberId);
        app(SidikDibuka::class)->catat($dokumen, $this->service()->pratinjau($dokumen)->sidik);
        $this->service()->setujui($this->hafida->user, $dokumen);

        return $dokumen->refresh();
    }
}
