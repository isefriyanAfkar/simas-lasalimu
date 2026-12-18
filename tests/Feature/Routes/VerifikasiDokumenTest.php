<?php

namespace Tests\Feature\Routes;

use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\PersetujuanDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\AlamatVerifikasi;
use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\SidikDibuka;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\SuratTindakLanjut;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Halaman verifikasi publik (tujuan QR): GET /verifikasi/{kode} untuk
 * persetujuan Sah, Dicabut, gugur, dan kode yang tidak ada; tanpa data
 * pribadi dan tanpa alasan pencabutan; tombol "Buka dokumen" hanya untuk
 * yang berhak; pembatas 30 per menit per IP; dan tautan lama
 * /verifikasi/laporan/{uuid} yang statis tanpa query. Memakai surat
 * tindak lanjut yang sebenarnya, hari ini 26 November 2026.
 */
class VerifikasiDokumenTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private const string TEKS_LAMA = 'Dokumen ini diterbitkan aplikasi SIMAS lama sebelum Juli 2027 dan tidak dapat diverifikasi lagi. Hubungi sekolah.';

    private User $bk;

    private User $kepala;

    private DokumenResmi $dokumen;

    private TindakLanjutPoin $tugas;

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
        $this->tugas = TindakLanjutPoin::query()->sole();
        $dokumen = app(DokumenResmiService::class)->susun($this->bk, 'surat-tindak-lanjut', $this->tugas->id, app(SuratTindakLanjut::class)->isianDari($this->bk, ['nomor_surat' => '421/SP/2026']));
        $this->dokumen = app(DokumenResmiService::class)->ajukan($this->bk, $dokumen);
    }

    private function setujui(): PersetujuanDokumen
    {
        $service = app(DokumenResmiService::class);
        $dokumen = $this->dokumen->refresh();

        app(SidikDibuka::class)->catat($dokumen, $service->pratinjau($dokumen)->sidik);

        return $service->setujui($this->kepala, $dokumen);
    }

    public function test_persetujuan_sah_menampilkan_status_dan_kolom_publik(): void
    {
        $persetujuan = $this->setujui();

        $this->get('/verifikasi/'.$persetujuan->kode_verifikasi)
            ->assertOk()
            ->assertSeeText('Sah')
            ->assertSeeText('SMA Negeri 1 Lasalimu')
            ->assertSeeText('Surat tindak lanjut')
            ->assertSeeText('421/SP/2026')
            ->assertSeeText('26 November 2026')
            ->assertSeeText($persetujuan->penanda_tangan_nama)
            ->assertDontSeeText('Dicabut')
            ->assertDontSeeText('Tidak ditemukan');
    }

    public function test_persetujuan_dicabut_tampil_dicabut_tanpa_alasan_pencabutan(): void
    {
        $persetujuan = $this->setujui();
        app(DokumenResmiService::class)->cabut($this->kepala, $this->dokumen, 'Alasan rahasia Budi Santoso salah ketik');

        $this->get('/verifikasi/'.$persetujuan->kode_verifikasi)
            ->assertOk()
            ->assertSeeText('Dicabut')
            ->assertDontSeeText('Alasan rahasia')
            ->assertDontSeeText('Budi Santoso')
            ->assertDontSeeText('Tidak berlaku — diganti versi yang lebih baru');
    }

    public function test_persetujuan_gugur_tampil_dicabut_dengan_teks_penggantian(): void
    {
        $persetujuan = $this->setujui();
        $dokumen = app(DokumenResmiService::class)->ubahIsian($this->bk, $this->dokumen->refresh(), app(SuratTindakLanjut::class)->isianDari($this->bk, ['nomor_surat' => '421/SP/2026-REV']));
        $this->assertSame('menunggu', $dokumen->status->value);

        $this->get('/verifikasi/'.$persetujuan->kode_verifikasi)
            ->assertOk()
            ->assertSeeText('Dicabut')
            ->assertSeeText('Tidak berlaku — diganti versi yang lebih baru');
    }

    public function test_persetujuan_baru_sesudah_gugur_mendapat_kode_baru_yang_sah(): void
    {
        $lama = $this->setujui();
        app(DokumenResmiService::class)->ubahIsian($this->bk, $this->dokumen->refresh(), app(SuratTindakLanjut::class)->isianDari($this->bk, ['nomor_surat' => '421/SP/2026-REV']));
        $baru = $this->setujui();

        $this->assertNotSame($lama->kode_verifikasi, $baru->kode_verifikasi);
        $this->get('/verifikasi/'.$baru->kode_verifikasi)->assertOk()->assertSeeText('Sah')->assertSeeText('421/SP/2026-REV');
        $this->get('/verifikasi/'.$lama->kode_verifikasi)->assertOk()->assertSeeText('Dicabut');
    }

    public function test_kode_yang_tidak_ada_atau_salah_bentuk_tampil_tidak_ditemukan(): void
    {
        $this->setujui();

        foreach ([str_repeat('a', 32), 'pendek', strtoupper(str_repeat('b', 32)).'x', str_repeat('1', 32), 'a b'] as $kode) {
            $this->get('/verifikasi/'.rawurlencode($kode))
                ->assertNotFound()
                ->assertSeeText('Tidak ditemukan')
                ->assertDontSeeText('Sah');
        }
    }

    public function test_salinan_yang_dirusak_tidak_tampil_sah(): void
    {
        $persetujuan = $this->setujui();
        PersetujuanDokumen::query()->whereKey($persetujuan->id)->update(['salinan' => str_replace('421/SP/2026', '999/PALSU', $persetujuan->salinan)]);

        $this->get('/verifikasi/'.$persetujuan->kode_verifikasi)
            ->assertNotFound()
            ->assertSeeText('Tidak ditemukan')
            ->assertDontSeeText('999/PALSU')
            ->assertDontSeeText('Sah');
    }

    public function test_halaman_publik_tidak_memuat_data_pribadi(): void
    {
        $persetujuan = $this->setujui();
        $badan = (string) $this->get('/verifikasi/'.$persetujuan->kode_verifikasi)->assertOk()->getContent();

        foreach ([(string) $this->siswa->user->name, (string) $this->siswa->nis, $this->rombel->nama, $this->tugas->tahap->label(), 'Pemicu'] as $rahasia) {
            $this->assertNotSame('', $rahasia);
            $this->assertStringNotContainsString($rahasia, $badan, "Halaman publik memuat \"{$rahasia}\".");
        }
    }

    public function test_tombol_buka_dokumen_hanya_untuk_yang_berhak(): void
    {
        $kode = $this->setujui()->kode_verifikasi;
        $url = route('dokumen.pdf', $this->dokumen);

        $this->get('/verifikasi/'.$kode)->assertOk()->assertDontSeeText('Buka dokumen')->assertDontSee($url, false);

        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create(), $this->akunGuru()] as $akun) {
            $this->actingAs($akun)->get('/verifikasi/'.$kode)->assertOk()->assertDontSeeText('Buka dokumen')->assertDontSee($url, false);
        }

        foreach ([$this->bk, $this->kepala] as $akun) {
            $this->actingAs($akun)->get('/verifikasi/'.$kode)->assertOk()->assertSeeText('Buka dokumen')->assertSee($url, false);
        }
    }

    public function test_url_qr_cocok_dengan_rute_verifikasi(): void
    {
        $kode = $this->setujui()->kode_verifikasi;
        $urlQr = app(AlamatVerifikasi::class)->urlUntuk($kode);

        $this->assertSame(route('verifikasi', $kode, false), parse_url($urlQr, PHP_URL_PATH));
        $this->assertSame('https://simas.sekolah.id/verifikasi/'.$kode, $urlQr);
        $this->get(parse_url($urlQr, PHP_URL_PATH))->assertOk()->assertSeeText('Sah');
    }

    public function test_tautan_lama_menampilkan_teks_tetap_tanpa_query(): void
    {
        $queri = [];
        DB::listen(function ($kueri) use (&$queri): void {
            $queri[] = $kueri->sql;
        });

        $respons = $this->get('/verifikasi/laporan/3f2504e0-4f89-41d3-9a0c-0305e82c3301');

        $respons->assertOk()->assertSeeText(self::TEKS_LAMA);
        $this->assertSame([], $queri, 'Tautan lama tidak boleh membuka database: '.implode(' | ', $queri));
    }

    public function test_tautan_lama_tidak_bentrok_dengan_rute_kode(): void
    {
        $this->get('/verifikasi/laporan/apa-saja')->assertOk()->assertSeeText(self::TEKS_LAMA);
    }

    public function test_permintaan_ke_31_dalam_semenit_dari_ip_yang_sama_ditolak(): void
    {
        RateLimiter::clear('verifikasi');
        $kode = str_repeat('a', 32);

        for ($i = 0; $i < 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/verifikasi/'.$kode)->assertNotFound();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/verifikasi/'.$kode)->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])->get('/verifikasi/'.$kode)->assertNotFound();
    }

    public function test_ipv6_dalam_satu_blok_64_berbagi_batas(): void
    {
        $kode = str_repeat('a', 32);

        for ($i = 0; $i < 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::'.dechex($i + 1)])->get('/verifikasi/'.$kode)->assertNotFound();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2:ffff::9'])->get('/verifikasi/'.$kode)->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])->get('/verifikasi/'.$kode)->assertNotFound();
    }

    public function test_tautan_lama_tidak_dibatasi(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get('/verifikasi/laporan/uuid-'.$i)->assertOk();
        }
    }
}
