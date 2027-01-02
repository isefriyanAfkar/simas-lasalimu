<?php

namespace Tests\Feature\Routes;

use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\BukuTamu\Services\CetakBukuTamu;
use App\Domains\BukuTamu\Services\PembatasKirimanTamu;
use App\Domains\BukuTamu\Services\RekapBukuTamu;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanBukuTamu;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Database\Seeders\PeranDanIzinSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Formulir publik /tamu: tanpa login, alamat lama, penutupan, jebakan bot,
 * batas kiriman, sesi kedaluwarsa, isian tampil sebagai teks, dan log tanpa
 * isi formulir.
 */
class FormulirTamuTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $sekolah = app(PengaturanSekolah::class);
        $sekolah->nama_sekolah = 'SMA Negeri Uji';
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);
    }

    public function test_formulir_terbuka_tanpa_login_dan_tanpa_istilah_golongan(): void
    {
        $this->get('/tamu')->assertOk()
            ->assertSee('Saya datang sebagai')
            ->assertSee('SMA Negeri Uji')
            ->assertSee('Orang tua/wali siswa')
            ->assertSee('Dinas atau pengawas')
            ->assertSee('Instansi, kampus, atau perusahaan')
            ->assertSee('name="'.'situs_web'.'"', false)
            ->assertDontSee('Umum')
            ->assertDontSee('Khusus');
    }

    public function test_dua_alamat_lama_dialihkan_dan_khusus_memilih_dinas(): void
    {
        $this->get('/tamu/umum')->assertRedirect('/tamu');
        $this->get('/tamu/khusus')->assertRedirect('/tamu?sebagai=dinas');

        $halaman = $this->get('/tamu?sebagai=dinas')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/value="dinas"\s+checked/', $halaman);
        $this->assertDoesNotMatchRegularExpression('/value="(orang_tua|instansi|lainnya)"\s+checked/', $halaman);
    }

    public function test_pilihan_tak_dikenal_di_alamat_tidak_memilih_apa_pun(): void
    {
        foreach (['/tamu?sebagai=xyz', '/tamu?sebagai[]=dinas'] as $alamat) {
            $halaman = $this->get($alamat)->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/type="radio"[^>]*checked/', $halaman, $alamat);
        }
    }

    public function test_kiriman_sah_disimpan_lalu_halaman_terima_kasih_tanpa_data_tamu(): void
    {
        $this->post('/tamu', $this->isian())->assertRedirect('/tamu/terima-kasih');

        $this->assertSame(1, Tamu::query()->count());
        $this->get('/tamu/terima-kasih')->assertOk()->assertSee('Terima kasih')->assertDontSee('Rina Wati')->assertDontSee('081234567890');
    }

    public function test_pilihan_tak_dikenal_ditolak_dengan_pesan_bukan_galat_server(): void
    {
        $this->post('/tamu', $this->isian(['jenis' => 'pejabat']))
            ->assertStatus(422)
            ->assertSee('Pilihan &quot;Saya datang sebagai&quot; tidak dikenal.', false)
            ->assertSee('value="Rina Wati"', false);

        $this->assertSame(0, Tamu::query()->count());
    }

    public function test_kiriman_berisi_array_tidak_merusak_halaman(): void
    {
        $this->post('/tamu', $this->isian(['nama' => ['a', 'b'], 'keperluan' => ['x']]))
            ->assertStatus(422)
            ->assertSee('name="nama"', false);

        $this->assertSame(0, Tamu::query()->count());
    }

    public function test_isian_html_yang_ditolak_tampil_sebagai_teks_di_formulir(): void
    {
        $this->post('/tamu', $this->isian(['nama' => '<script>alert(1)</script>', 'saran' => '</textarea><b>x</b>', 'keperluan' => '']))
            ->assertStatus(422)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('</textarea><b>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_token_tidak_cocok_menampilkan_pesan_dan_isian_lalu_kirim_ulang_tersimpan_sekali(): void
    {
        $this->nyalakanPemeriksaanToken();
        $this->get('/tamu');

        $ditolak = $this->post('/tamu', $this->isian(['_token' => 'basi', 'saran' => 'Parkirnya sempit']));
        $halaman = $this->yangDilihatTamu($ditolak);

        $halaman->assertSee('Halaman sudah terlalu lama terbuka');
        $this->assertSame(419, $ditolak->getStatusCode());
        $isianTampil = $this->isianDiFormulir((string) $halaman->getContent());
        $this->assertSame(['instansi', 'Rina Wati', 'Universitas Halu Oleo', 'Observasi', '081234567890', 'Parkirnya sempit'], [
            $isianTampil['jenis'], $isianTampil['nama'], $isianTampil['asal'], $isianTampil['keperluan'], $isianTampil['nomor_hp'], $isianTampil['saran'],
        ]);
        $this->assertSame(0, Tamu::query()->count());

        $this->post('/tamu', $isianTampil)->assertRedirect('/tamu/terima-kasih');
        $this->assertSame(1, Tamu::query()->count());
    }

    public function test_validasi_gagal_tetap_berpesan_walau_tab_lain_meminta_halaman_lebih_dulu(): void
    {
        $this->nyalakanPemeriksaanToken();
        $token = $this->isianDiFormulir((string) $this->get('/tamu')->getContent())['_token'];

        $ditolak = $this->post('/tamu', $this->isian(['_token' => $token, 'keperluan' => '']));
        $halaman = $this->yangDilihatTamu($ditolak);

        $halaman->assertSee('Keperluan wajib diisi.');
        $this->assertSame(422, $ditolak->getStatusCode());
        $isianTampil = $this->isianDiFormulir((string) $halaman->getContent());
        $this->assertSame('Rina Wati', $isianTampil['nama']);

        $this->post('/tamu', array_merge($isianTampil, ['keperluan' => 'Observasi']))->assertRedirect('/tamu/terima-kasih');
        $this->assertSame(1, Tamu::query()->count());
    }

    public function test_batas_tercapai_menampilkan_pesan_dan_isian_lalu_bisa_dikirim_ulang(): void
    {
        for ($i = 0; $i < PembatasKirimanTamu::BATAS; $i++) {
            $this->post('/tamu', $this->isian(['nama' => "Tamu {$i}"]));
        }

        $ditolak = $this->post('/tamu', $this->isian(['nama' => 'Kelebihan']));
        $halaman = $this->yangDilihatTamu($ditolak);

        $halaman->assertSee('Terlalu banyak kiriman');
        $this->assertSame(429, $ditolak->getStatusCode());
        $isianTampil = $this->isianDiFormulir((string) $halaman->getContent());
        $this->assertSame('Kelebihan', $isianTampil['nama']);

        $this->travel(PembatasKirimanTamu::JENDELA_DETIK + 1)->seconds();
        $this->post('/tamu', $isianTampil)->assertRedirect('/tamu/terima-kasih');
        $this->assertSame(1, Tamu::query()->where('nama', 'Kelebihan')->count());
        RateLimiter::clear('buku-tamu:127.0.0.1');
    }

    public function test_halaman_terima_kasih_tidak_bergantung_pada_sesi(): void
    {
        $this->post('/tamu', $this->isian())->assertRedirect('/tamu/terima-kasih');
        $this->get('/admin/login');
        $this->flushSession();

        $this->get('/tamu/terima-kasih')->assertOk()->assertSee('Kunjungan Anda sudah tercatat');
    }

    public function test_sesi_kedaluwarsa_di_halaman_lain_tidak_berubah(): void
    {
        $this->nyalakanPemeriksaanToken();
        Route::post('/uji-halaman-lain', fn () => 'ok')->middleware('web');

        $this->post('/uji-halaman-lain', ['_token' => 'basi'])
            ->assertStatus(419)
            ->assertDontSee('Halaman sudah terlalu lama terbuka')
            ->assertDontSee('Saya datang sebagai');
    }

    public function test_kolom_jebakan_terisi_tampak_berhasil_tetapi_disimpan_bertanda_sampah(): void
    {
        $this->travelTo('2026-12-21 08:15:00');

        $this->post('/tamu', $this->isian(['situs_web' => 'http://spam.example']))->assertRedirect('/tamu/terima-kasih');

        $tamu = Tamu::query()->sole();
        $this->assertSame('2026-12-21 08:15:00', $tamu->ditandai_sampah_pada?->format('Y-m-d H:i:s'));
        $this->assertNull($tamu->ditandai_sampah_oleh);
        $this->assertSame('Rina Wati', $tamu->nama);
    }

    public function test_kiriman_jebakan_dicatat_hanya_nomornya(): void
    {
        $this->post('/tamu', $this->isian(['situs_web' => 'http://spam.example']))->assertRedirect('/tamu/terima-kasih');

        $catatan = Activity::query()->where('log_name', BukuTamuService::LOG_NAME)->sole();
        $this->assertSame('tamu_jebakan_bot', $catatan->event);
        $this->assertSame((int) Tamu::query()->sole()->getKey(), (int) $catatan->subject_id);
        $this->assertNull($catatan->causer_id);

        $isi = (string) json_encode($catatan->toArray());

        foreach (['Rina', 'Halu Oleo', 'Observasi', '081234567890', 'spam.example'] as $rahasia) {
            $this->assertStringNotContainsString($rahasia, $isi);
        }
    }

    public function test_kiriman_asli_sesudah_jebakan_berisi_sama_tetap_masuk_daftar(): void
    {
        $this->post('/tamu', $this->isian(['situs_web' => 'x']))->assertRedirect('/tamu/terima-kasih');
        $this->post('/tamu', $this->isian(['situs_web' => 'x']))->assertRedirect('/tamu/terima-kasih');
        $this->post('/tamu', $this->isian())->assertRedirect('/tamu/terima-kasih');

        $this->assertSame(2, Tamu::query()->count());
        $this->assertSame(1, Tamu::query()->whereNull('ditandai_sampah_pada')->count());
    }

    public function test_kiriman_jebakan_tetap_terhitung_dalam_batas_kiriman(): void
    {
        for ($i = 0; $i < PembatasKirimanTamu::BATAS; $i++) {
            $this->post('/tamu', $this->isian(['nama' => "Bot {$i}", 'situs_web' => 'x']))->assertRedirect('/tamu/terima-kasih');
        }

        $this->post('/tamu', $this->isian(['situs_web' => 'x']))->assertStatus(429);
        $this->assertSame(PembatasKirimanTamu::BATAS, Tamu::query()->count());
        RateLimiter::clear('buku-tamu:127.0.0.1');
    }

    public function test_kiriman_jebakan_yang_tidak_lengkap_dijawab_seperti_kiriman_biasa(): void
    {
        $this->post('/tamu', $this->isian(['situs_web' => 'x', 'keperluan' => '']))
            ->assertStatus(422)
            ->assertSee('Keperluan wajib diisi.');

        $this->assertSame(0, Tamu::query()->count());
    }

    public function test_kiriman_jebakan_tidak_masuk_rekap_dan_pdf(): void
    {
        $this->travelTo('2026-12-21 08:15:00');
        $this->post('/tamu', $this->isian(['nama' => 'Bot Iklan', 'situs_web' => 'x', 'jumlah_orang' => '40']));
        $this->post('/tamu', $this->isian());
        $this->seed(PeranDanIzinSeeder::class);
        $operator = User::factory()->operator()->create();

        $rekap = app(RekapBukuTamu::class)->bulan($operator, 2026, 12);

        $this->assertSame(['kunjungan' => 1, 'orang' => 1], $rekap['total']);
        $this->assertSame(['Rina Wati'], array_column($rekap['tamu'], 'nama'));
        $this->assertStringNotContainsString('Bot Iklan', app(CetakBukuTamu::class)->htmlRekap($operator, 2026, 12));
    }

    public function test_kiriman_ganda_lewat_formulir_tidak_menambah_baris(): void
    {
        $this->post('/tamu', $this->isian())->assertRedirect('/tamu/terima-kasih');
        $this->post('/tamu', $this->isian())->assertRedirect('/tamu/terima-kasih');

        $this->assertSame(1, Tamu::query()->count());
    }

    public function test_batas_kiriman_per_alamat_ditolak_dengan_pesan_dan_dicatat_sekali_tanpa_isi(): void
    {
        Log::spy();

        for ($i = 0; $i < PembatasKirimanTamu::BATAS; $i++) {
            $this->post('/tamu', $this->isian(['nama' => "Tamu {$i}"]))->assertRedirect('/tamu/terima-kasih');
        }

        $this->post('/tamu', $this->isian(['nama' => 'Kelebihan']))->assertStatus(429)->assertSee('Terlalu banyak kiriman');
        $this->post('/tamu', $this->isian(['nama' => 'Kelebihan dua']))->assertStatus(429);

        $this->assertSame(PembatasKirimanTamu::BATAS, Tamu::query()->count());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $pesan, array $konteks): bool => str_contains($pesan, 'batas kiriman')
                && ! str_contains(json_encode($konteks), 'Kelebihan') && ! str_contains(json_encode($konteks), '081234567890'),
        );

        // Alamat lain tidak ikut terblokir.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/tamu', $this->isian(['nama' => 'Jaringan lain']))->assertRedirect('/tamu/terima-kasih');
    }

    public function test_batas_pulih_setelah_jendela_berlalu(): void
    {
        for ($i = 0; $i <= PembatasKirimanTamu::BATAS; $i++) {
            $this->post('/tamu', $this->isian(['nama' => "Tamu {$i}"]));
        }

        $this->travel(PembatasKirimanTamu::JENDELA_DETIK + 1)->seconds();

        $this->post('/tamu', $this->isian(['nama' => 'Sesudah jeda']))->assertRedirect('/tamu/terima-kasih');
        RateLimiter::clear('buku-tamu:127.0.0.1');
    }

    public function test_formulir_ditutup_menampilkan_pesan_sopan_dan_tidak_menyimpan(): void
    {
        $pengaturan = app(PengaturanBukuTamu::class);
        $pengaturan->formulir_dibuka = false;
        $pengaturan->save();

        $this->get('/tamu')->assertOk()->assertSee('ditutup sementara')->assertDontSee('name="nama"', false);

        $this->post('/tamu', $this->isian())->assertStatus(403)->assertSee('ditutup sementara');
        $this->post('/tamu', $this->isian(['situs_web' => 'x']))->assertStatus(403)->assertSee('ditutup sementara');
        $this->assertSame(0, Tamu::query()->count());
    }

    public function test_isian_raksasa_dan_kolom_liar_tidak_ditampilkan_ulang_dan_tidak_masuk_sesi(): void
    {
        $halaman = (string) $this->post('/tamu', $this->isian([
            'nama' => str_repeat('a', 2001),
            'asal' => str_repeat('b', 2000),
            'liar' => 'kolom di luar formulir',
        ]))->assertStatus(422)->getContent();

        $this->assertStringNotContainsString(str_repeat('a', 2001), $halaman);
        $this->assertStringNotContainsString('kolom di luar formulir', $halaman);
        $this->assertStringContainsString(str_repeat('b', 2000), $halaman);
        $this->assertNull(session()->getOldInput('asal'));
    }

    public function test_galat_simpan_tidak_membocorkan_isi_formulir_ke_laporan(): void
    {
        Exceptions::fake();
        $this->mock(BukuTamuService::class, function (MockInterface $tiruan): void {
            $tiruan->shouldReceive('formulirDibuka')->andReturn(true);
            $tiruan->shouldReceive('catat')->andThrow(new QueryException('mysql', 'insert into buku_tamu values (?)', ['Rina Wati'], new RuntimeException('081234567890')));
        });

        $this->post('/tamu', $this->isian())->assertStatus(503)->assertSee('isian belum tersimpan')->assertSee('value="Rina Wati"', false);

        Exceptions::assertReported(
            fn (RuntimeException $laporan): bool => ! str_contains($laporan->getMessage(), 'Rina') && ! str_contains($laporan->getMessage(), '0812'),
        );
        Exceptions::assertNotReported(QueryException::class);
    }

    /**
     * Laravel melewati pemeriksaan token saat lingkungan "testing"; lingkungan
     * diganti supaya kiriman diperiksa seperti di server.
     */
    private function nyalakanPemeriksaanToken(): void
    {
        $this->app['env'] = 'local';
    }

    /**
     * Halaman yang akhirnya dilihat tamu. Bila jawaban kiriman berupa
     * pengalihan, permintaan lain (tab admin) menyela lebih dulu.
     *
     * @param  TestResponse<Response>  $jawaban
     * @return TestResponse<Response>
     */
    private function yangDilihatTamu(TestResponse $jawaban): TestResponse
    {
        if (! $jawaban->isRedirect()) {
            return $jawaban;
        }

        // Halaman bersesi; "/" tanpa sesi sehingga tidak menggeser data flash.
        $this->get('/admin/login');

        return $this->get((string) $jawaban->headers->get('Location'));
    }

    /**
     * Isian yang akan dikirim browser dari formulir di halaman itu.
     *
     * @return array<string, string>
     */
    private function isianDiFormulir(string $html): array
    {
        $dokumen = new DOMDocument;
        @$dokumen->loadHTML('<?xml encoding="UTF-8">'.$html);
        $cari = new DOMXPath($dokumen);
        $isian = [];

        foreach ($cari->query('//form//input') as $masukan) {
            if ($masukan->getAttribute('type') !== 'radio' || $masukan->hasAttribute('checked')) {
                $isian[$masukan->getAttribute('name')] = $masukan->getAttribute('value');
            }
        }

        foreach ($cari->query('//form//textarea') as $area) {
            $isian[$area->getAttribute('name')] = $area->textContent;
        }

        return $isian;
    }

    /**
     * @param  array<string, mixed>  $perubahan
     * @return array<string, mixed>
     */
    private function isian(array $perubahan = []): array
    {
        return array_merge([
            'jenis' => 'instansi',
            'nama' => 'Rina Wati',
            'asal' => 'Universitas Halu Oleo',
            'keperluan' => 'Observasi',
            'nomor_hp' => '081234567890',
        ], $perubahan);
    }
}
