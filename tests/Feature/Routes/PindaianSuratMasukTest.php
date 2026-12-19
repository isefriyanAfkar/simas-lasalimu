<?php

namespace Tests\Feature\Routes;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\SuratMasuk;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MenyiapkanSuratKeluar;
use Tests\TestCase;

/**
 * Pindaian surat masuk disajikan lewat rute berizin (surat-masuk.pindaian)
 * kepada akun yang boleh melihat register: petugas, kepala sekolah yang
 * menjabat, operator, dan super admin. Path hanya dari
 * SuratMasukService::pathPindaianUntukDisajikan; tidak pernah URL publik.
 */
class PindaianSuratMasukTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MenyiapkanSuratKeluar;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private const string PATH = 'pindaian-surat-masuk/2026/contoh.png';

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanSuratKeluar();
        Storage::fake('local');
    }

    private function suratBerpindaian(string $path = self::PATH): SuratMasuk
    {
        Storage::disk('local')->put($path, (string) base64_decode(self::PNG));

        return SuratMasuk::factory()->create(['tahun' => 2026, 'urut' => 7, 'pindaian' => $path]);
    }

    private function rute(SuratMasuk $surat): string
    {
        return route('surat-masuk.pindaian', $surat);
    }

    public function test_tamu_diarahkan_ke_halaman_masuk(): void
    {
        $surat = $this->suratBerpindaian();

        $this->get($this->rute($surat))->assertRedirect();
        $this->assertGuest();
    }

    public function test_petugas_kepala_sekolah_operator_dan_super_admin_membuka_pindaian_dengan_header_aman(): void
    {
        $surat = $this->suratBerpindaian();

        $penonton = [
            'petugas' => $this->petugas,
            'kepala sekolah' => $this->kepala->user,
            'operator' => User::factory()->operator()->create(),
            'super admin' => User::factory()->superAdmin()->create(),
        ];

        foreach ($penonton as $nama => $akun) {
            $respons = $this->actingAs($akun)->get($this->rute($surat));

            $respons->assertOk();
            $respons->assertHeader('Content-Type', 'image/png');
            $respons->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('no-store', (string) $respons->headers->get('Cache-Control'), $nama);
            $this->assertStringContainsString('private', (string) $respons->headers->get('Cache-Control'), $nama);
            $this->assertSame('inline; filename=surat-masuk-2026-007.png', $respons->headers->get('Content-Disposition'), $nama);
        }
    }

    public function test_isi_berkas_yang_dikirim_sama_dengan_pindaian_tersimpan(): void
    {
        $surat = $this->suratBerpindaian();

        $this->actingAs($this->petugas)->get($this->rute($surat))->assertStreamedContent((string) base64_decode(self::PNG));
    }

    public function test_guru_biasa_tendik_bukan_petugas_dan_akun_tanpa_hak_ditolak(): void
    {
        $surat = $this->suratBerpindaian();

        $akunLain = [
            'guru biasa' => Ptk::factory()->create()->user,
            'tendik bukan petugas' => Ptk::factory()->tendik()->create()->user,
            'akun tanpa peran' => User::factory()->create(),
        ];

        foreach ($akunLain as $nama => $akun) {
            $this->actingAs($akun)->get($this->rute($surat))->assertForbidden();
        }
    }

    public function test_petugas_yang_dicabut_dari_pengaturan_langsung_kehilangan_akses(): void
    {
        $surat = $this->suratBerpindaian();

        $this->actingAs($this->petugas)->get($this->rute($surat))->assertOk();

        $this->aturPetugasPersuratan([]);

        $this->get($this->rute($surat))->assertForbidden();
    }

    public function test_super_admin_yang_dinonaktifkan_dengan_sesi_masih_hidup_ditolak(): void
    {
        $surat = $this->suratBerpindaian();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->actingAs($superAdmin)->get($this->rute($surat))->assertOk();

        $superAdmin->update(['status_aktif' => false]);

        $this->get($this->rute($surat))->assertForbidden();
    }

    public function test_surat_batal_pindaiannya_tetap_bisa_dibuka(): void
    {
        $surat = $this->suratBerpindaian();
        $surat->update(['dibatalkan_pada' => now(), 'dibatalkan_oleh' => $this->petugas->id, 'alasan_batal' => 'Salah catat']);

        $this->actingAs($this->petugas)->get($this->rute($surat))->assertOk();
    }

    public function test_surat_tanpa_pindaian_dan_berkas_hilang_memberi_404(): void
    {
        $tanpa = SuratMasuk::factory()->create(['pindaian' => null]);
        $hilang = SuratMasuk::factory()->create(['pindaian' => 'pindaian-surat-masuk/2026/tidak-ada.png']);

        $this->actingAs($this->petugas);
        $this->get($this->rute($tanpa))->assertNotFound();
        $this->get($this->rute($hilang))->assertNotFound();
    }

    public function test_path_di_luar_folder_pindaian_tidak_pernah_disajikan(): void
    {
        Storage::disk('local')->put('rahasia/akta.png', (string) base64_decode(self::PNG));
        Storage::disk('local')->put('pindaian-surat-masuk/2026/dalam/akta.png', (string) base64_decode(self::PNG));

        $this->actingAs($this->petugas);

        foreach (['pindaian-surat-masuk/2026/../../rahasia/akta.png', 'rahasia/akta.png', 'pindaian-surat-masuk/2026/dalam/akta.png', 'pindaian-surat-masuk/abc/akta.png'] as $path) {
            $surat = SuratMasuk::factory()->create(['pindaian' => $path]);

            $this->get($this->rute($surat))->assertNotFound();
        }
    }

    public function test_berkas_yang_isinya_bukan_pdf_jpg_atau_png_tidak_disajikan(): void
    {
        Storage::disk('local')->put('pindaian-surat-masuk/2026/palsu.png', '<html><script>alert(1)</script></html>');
        $surat = SuratMasuk::factory()->create(['pindaian' => 'pindaian-surat-masuk/2026/palsu.png']);

        $this->actingAs($this->petugas)->get($this->rute($surat))->assertNotFound();
    }

    public function test_surat_yang_tidak_ada_memberi_404(): void
    {
        $this->actingAs($this->petugas)->get('/surat-masuk/99999/pindaian')->assertNotFound();
    }

    /**
     * @param  list<int>  $idPtk
     */
    private function aturPetugasPersuratan(array $idPtk): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->petugas_persuratan_ptk_ids = $idPtk;
        $pengaturan->save();
        $this->lupakanInstanceSuratKeluar();
    }
}
