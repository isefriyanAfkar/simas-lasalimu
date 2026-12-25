<?php

namespace Tests\Feature\Routes;

use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\BukuTamu\Services\PembatasKirimanTamu;
use App\Domains\Foundation\Settings\PengaturanBukuTamu;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\MockInterface;
use RuntimeException;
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

    public function test_pilihan_tak_dikenal_kembali_dengan_pesan_bukan_galat_server(): void
    {
        $this->followingRedirects()->from('/tamu')->post('/tamu', $this->isian(['jenis' => 'pejabat']))
            ->assertOk()
            ->assertSee('Pilihan &quot;Saya datang sebagai&quot; tidak dikenal.', false)
            ->assertSee('value="Rina Wati"', false);

        $this->assertSame(0, Tamu::query()->count());
    }

    public function test_kiriman_berisi_array_tidak_merusak_halaman(): void
    {
        $this->from('/tamu')->post('/tamu', $this->isian(['nama' => ['a', 'b'], 'keperluan' => ['x']]))->assertRedirect('/tamu');

        $this->get('/tamu')->assertOk();
        $this->assertSame(0, Tamu::query()->count());
    }

    public function test_isian_lama_html_tampil_sebagai_teks_di_formulir(): void
    {
        $this->from('/tamu')->post('/tamu', $this->isian(['nama' => '<script>alert(1)</script>', 'keperluan' => '']));

        $this->get('/tamu')->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_kolom_jebakan_terisi_tampak_berhasil_tetapi_tidak_disimpan(): void
    {
        $this->post('/tamu', $this->isian(['situs_web' => 'http://spam.example']))->assertRedirect('/tamu/terima-kasih');

        $this->assertSame(0, Tamu::query()->count());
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

        $this->from('/tamu')->post('/tamu', $this->isian())->assertRedirect('/tamu');
        $this->assertSame(0, Tamu::query()->count());
    }

    public function test_sesi_kedaluwarsa_kembali_ke_formulir_dengan_pesan_jelas(): void
    {
        $permintaan = Request::create('/tamu', 'POST', $this->isian(['_token' => 'basi']));
        $permintaan->setLaravelSession(app('session.store'));
        $this->app->instance('request', $permintaan);

        $respons = app(ExceptionHandler::class)->render($permintaan, new TokenMismatchException('CSRF token mismatch.'));

        $this->assertSame(302, $respons->getStatusCode());
        $this->assertSame(route('tamu'), $respons->headers->get('Location'));
        $this->assertStringContainsString('terlalu lama', (string) json_encode(session()->get('errors')?->getBag('default')->all()));
        $this->assertSame('Rina Wati', session()->getOldInput('nama'));
        $this->assertNull(session()->getOldInput('_token'));
    }

    public function test_isian_raksasa_tidak_disimpan_di_sesi_saat_validasi_gagal(): void
    {
        $this->from('/tamu')->post('/tamu', $this->isian([
            'nama' => str_repeat('a', 2001),
            'asal' => str_repeat('b', 2000),
            'liar' => 'kolom di luar formulir',
        ]))->assertRedirect('/tamu');

        $this->assertNull(session()->getOldInput('nama'));
        $this->assertNull(session()->getOldInput('liar'));
        $this->assertSame(str_repeat('b', 2000), session()->getOldInput('asal'));
        $this->assertSame('Observasi', session()->getOldInput('keperluan'));
    }

    public function test_isian_raksasa_dan_kolom_liar_tidak_disimpan_di_sesi_saat_sesi_kedaluwarsa(): void
    {
        $permintaan = Request::create('/tamu', 'POST', $this->isian(['_token' => 'basi', 'keperluan' => str_repeat('x', 5000), 'liar' => 'kolom di luar formulir']));
        $permintaan->setLaravelSession(app('session.store'));
        $this->app->instance('request', $permintaan);

        app(ExceptionHandler::class)->render($permintaan, new TokenMismatchException('CSRF token mismatch.'));

        $this->assertSame('Rina Wati', session()->getOldInput('nama'));
        $this->assertNull(session()->getOldInput('keperluan'));
        $this->assertNull(session()->getOldInput('liar'));
    }

    public function test_galat_simpan_tidak_membocorkan_isi_formulir_ke_laporan(): void
    {
        Exceptions::fake();
        $this->mock(BukuTamuService::class, function (MockInterface $tiruan): void {
            $tiruan->shouldReceive('catat')->andThrow(new QueryException('mysql', 'insert into buku_tamu values (?)', ['Rina Wati'], new RuntimeException('081234567890')));
        });

        $this->from('/tamu')->post('/tamu', $this->isian())->assertRedirect('/tamu')->assertSessionHasErrors('formulir');

        Exceptions::assertReported(
            fn (RuntimeException $laporan): bool => ! str_contains($laporan->getMessage(), 'Rina') && ! str_contains($laporan->getMessage(), '0812'),
        );
        Exceptions::assertNotReported(QueryException::class);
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
