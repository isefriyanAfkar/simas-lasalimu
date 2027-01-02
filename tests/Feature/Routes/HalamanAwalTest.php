<?php

namespace Tests\Feature\Routes;

use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanBukuTamu;
use App\Domains\Foundation\Settings\PengaturanHalamanDepan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Halaman depan publik di "/": terbuka tanpa masuk dan tanpa sesi, hanya
 * memuat bagian yang ada isinya, tidak menuju bagian yang tersembunyi, dan
 * tetap terbuka bila pengaturan atau database bermasalah.
 */
class HalamanAwalTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2027-01-02 09:00:00');
        $this->aturSekolah(['nama_sekolah' => 'SMA Negeri Uji', 'alamat' => null, 'telepon' => null, 'email' => null, 'logo' => null]);
    }

    public function test_beranda_terbuka_untuk_umum_dengan_nama_sekolah_dan_tombol_masuk(): void
    {
        $response = $this->get('/')->assertOk()->assertSee('SMA Negeri Uji');

        $this->assertSame($this->urlMasuk('admin'), $this->tautanDi($response->getContent(), '//header')['Masuk SIMAS']);
    }

    public function test_tanpa_sesi_dan_tanpa_cookie(): void
    {
        $this->assertSame([], $this->get('/')->headers->getCookies());
    }

    public function test_kartu_akses_cepat_mengikuti_bagian_yang_ada(): void
    {
        $this->assertSame(
            ['Isi Buku Tamu' => route('tamu'), 'Masuk SIMAS' => $this->urlMasuk('admin')],
            $this->kartuAkses($this->halaman()),
        );

        $this->aturSekolah(['telepon' => '0402-111222']);

        $this->assertSame(
            ['Kontak sekolah' => '#kontak', 'Isi Buku Tamu' => route('tamu'), 'Masuk SIMAS' => $this->urlMasuk('admin')],
            $this->kartuAkses($this->halaman()),
        );
    }

    public function test_enam_layanan_menuju_halaman_masuk_yang_benar(): void
    {
        $html = $this->halaman();
        $xpath = $this->xpath($html);
        $layanan = [];

        foreach ($xpath->query('//section[@id="layanan"]//li') as $kartu) {
            $judul = trim((string) $xpath->query('.//h3', $kartu)->item(0)?->textContent);
            $tautan = $xpath->query('.//a/@href', $kartu)->item(0);
            $layanan[$judul] = $tautan?->nodeValue;
        }

        $this->assertSame([
            'Presensi Gerbang' => $this->urlMasuk('admin'),
            'Jurnal dan Presensi Kelas' => $this->urlMasuk('guru'),
            'E-POIN' => $this->urlMasuk('guru'),
            'Perpustakaan' => $this->urlMasuk('guru'),
            'Persuratan dan Dokumen' => $this->urlMasuk('guru'),
            'Buku Tamu' => route('tamu'),
        ], $layanan);
        $this->assertStringContainsString('Akun SIMAS saat ini untuk guru dan petugas.', $this->teks($html));
    }

    public function test_buku_tamu_ditutup_menghilangkan_kartu_dan_semua_tautannya(): void
    {
        $this->aturBukuTamu(false);

        $html = $this->halaman();

        $this->assertArrayNotHasKey('Isi Buku Tamu', $this->kartuAkses($html));
        $this->assertStringNotContainsString('href="'.route('tamu').'"', $html);
        $this->assertStringContainsString('Sedang ditutup sementara', $this->teks($html));
    }

    public function test_tanpa_kontak_bagian_menu_dan_kartunya_hilang(): void
    {
        $html = $this->halaman();

        $this->assertStringNotContainsString('id="kontak"', $html);
        $this->assertStringNotContainsString('href="#kontak"', $html);
    }

    public function test_kontak_hanya_memuat_baris_yang_terisi(): void
    {
        $this->aturSekolah(['telepon' => '0402-111222']);

        $html = $this->halaman();
        $kontak = $this->teks($html, '//*[@id="kontak"]');

        $this->assertStringContainsString('Telepon', $kontak);
        $this->assertStringContainsString('href="tel:0402111222"', $html);

        foreach (['Alamat', 'Email', 'WhatsApp', 'Jam layanan', 'Buka di Google Maps'] as $tidakAda) {
            $this->assertStringNotContainsString($tidakAda, $kontak);
        }

        $this->assertSame('#kontak', $this->tautanDi($html, '//header')['Kontak']);
    }

    public function test_kontak_lengkap_dengan_tautan_telepon_whatsapp_email_dan_peta(): void
    {
        $this->aturSekolah(['alamat' => 'Jalan Poros Lasalimu', 'telepon' => '(0402) 111-222', 'email' => 'kantor@sekolah.sch.id']);
        $this->setel(['whatsapp' => '6281234567890', 'jam_layanan' => "Senin-Jumat\n07.00-14.00", 'tautan_peta' => 'https://maps.app.goo.gl/AbC123']);

        $html = $this->halaman();
        $kontak = $this->teks($html, '//*[@id="kontak"]');

        foreach (['Jalan Poros Lasalimu', '(0402) 111-222', 'kantor@sekolah.sch.id', '081234567890', "Senin-Jumat\n07.00-14.00", 'Buka di Google Maps'] as $ada) {
            $this->assertStringContainsString($ada, $kontak);
        }

        foreach (['tel:0402111222', 'mailto:kantor@sekolah.sch.id', 'https://wa.me/6281234567890', 'https://maps.app.goo.gl/AbC123'] as $tautan) {
            $this->assertStringContainsString('href="'.$tautan.'"', $html);
        }

        $this->assertJangkarBersasaran($html);
    }

    public function test_setiap_tautan_jangkar_punya_sasaran(): void
    {
        $this->assertJangkarBersasaran($this->halaman());

        $this->aturBukuTamu(false);
        $this->assertJangkarBersasaran($this->halaman());
    }

    public function test_isian_berisi_skrip_tampil_sebagai_tulisan(): void
    {
        $this->aturSekolah(['nama_sekolah' => '<b>Uji</b>', 'alamat' => '<script>alert(1)</script>']);
        $this->setel(['jam_layanan' => '<img src=x onerror=alert(2)>']);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x', false)
            ->assertDontSee('<b>Uji</b>', false)
            ->assertSee('<script>alert(1)</script>');
    }

    public function test_tidak_ada_keluaran_mentah_di_tampilan_halaman_depan(): void
    {
        $berkas = glob(resource_path('views/halaman-depan/*.blade.php'));
        $this->assertNotEmpty($berkas);

        foreach ($berkas as $satu) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents($satu), $satu);
        }
    }

    public function test_mesin_pencari_ditolak_sampai_diizinkan(): void
    {
        config(['simas.izinkan_mesin_pencari' => false]);
        $this->get('/')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);

        config(['simas.izinkan_mesin_pencari' => true]);
        $this->get('/')
            ->assertHeaderMissing('X-Robots-Tag')
            ->assertDontSee('name="robots"', false);
    }

    public function test_judul_deskripsi_dan_alamat_untuk_dibagikan(): void
    {
        $html = $this->halaman();

        $this->assertStringContainsString('<title>SMA Negeri Uji</title>', $html);
        $this->assertSame('SMA Negeri Uji', $this->meta($html, 'og:title'));
        $this->assertSame('Situs resmi SMA Negeri Uji', $this->meta($html, 'og:description'));
        $this->assertSame(url('/'), $this->meta($html, 'og:url'));
        $this->assertNull($this->meta($html, 'og:image'));

        $this->setel(['slide1_teks' => 'Selamat datang di sekolah kami.', 'slide1_judul' => 'Halo']);

        $this->assertSame('Selamat datang di sekolah kami.', $this->meta($this->halaman(), 'og:description'));
    }

    public function test_tidak_meminta_apa_pun_ke_server_lain(): void
    {
        Storage::disk('public')->put('logo-sekolah/logo.png', 'isi');
        $this->aturSekolah(['logo' => 'logo-sekolah/logo.png']);

        $html = $this->halaman();
        preg_match_all('/<(?:link|script|img|source|iframe)\b[^>]*?\b(?:href|src|srcset)="([^"]+)"/i', $html, $unsur);
        preg_match_all('/url\(\s*[\'"]?([^\'")]+)/i', $html, $gaya);
        $alamat = [...$unsur[1], ...$gaya[1]];

        $this->assertNotEmpty($alamat);

        foreach ($alamat as $satu) {
            $this->assertTrue(
                str_starts_with($satu, url('/')) || str_starts_with($satu, (string) config('app.url')) || (str_starts_with($satu, '/') && ! str_starts_with($satu, '//')),
                $satu,
            );
        }

        $this->assertStringContainsString('fonts/plus-jakarta-sans/plus-jakarta-sans-latin.woff2', $html);
        $this->assertFileExists(public_path('fonts/plus-jakarta-sans/plus-jakarta-sans-latin.woff2'));
        $this->assertFileExists(public_path('fonts/plus-jakarta-sans/OFL.txt'));
    }

    public function test_logo_tampil_hanya_bila_berkasnya_ada(): void
    {
        $this->aturSekolah(['logo' => 'logo-sekolah/hilang.png']);
        $this->assertStringNotContainsString('hilang.png', $this->halaman());

        Storage::disk('public')->put('logo-sekolah/ada.png', 'isi');
        $this->aturSekolah(['logo' => 'logo-sekolah/ada.png']);
        $this->assertStringContainsString('logo-sekolah/ada.png', $this->halaman());
    }

    public function test_tidak_memuat_nama_atau_nis_siswa_dan_nama_guru(): void
    {
        $siswa = Siswa::factory()->count(3)->create();
        $guru = Ptk::factory()->count(3)->create();

        $html = $this->halaman();

        $dicari = [
            ...$siswa->map(fn (Siswa $satu): string => e($satu->user->name))->all(),
            ...$siswa->pluck('nis')->all(),
            ...$guru->map(fn (Ptk $satu): string => e($satu->user->name))->all(),
        ];

        $this->assertCount(9, array_filter($dicari));

        foreach ($dicari as $satu) {
            $this->assertStringNotContainsString((string) $satu, $html);
        }
    }

    public function test_tetap_terbuka_bila_pengaturan_belum_ada(): void
    {
        DB::table('settings')->delete();
        $this->lupakanPengaturan();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString((string) config('app.name'), $html);
        $this->assertSame($this->urlMasuk('admin'), $this->tautanDi($html, '//header')['Masuk SIMAS']);
        $this->assertStringContainsString('Layanan digital', $html);
    }

    public function test_tetap_terbuka_bila_database_gagal(): void
    {
        Exceptions::fake();
        $this->lupakanPengaturan();
        DB::listen(function (): void {
            throw new RuntimeException('database gagal');
        });

        $this->get('/')->assertOk()->assertSee('Masuk SIMAS')->assertSee('Layanan digital');

        Exceptions::assertReported(RuntimeException::class);
    }

    private function halaman(): string
    {
        return (string) $this->get('/')->assertOk()->getContent();
    }

    private function urlMasuk(string $panel): string
    {
        return (string) Filament::getPanel($panel)->getLoginUrl();
    }

    private function xpath(string $html): DOMXPath
    {
        $dokumen = new DOMDocument;
        @$dokumen->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dokumen);
    }

    /**
     * @return array<string, string> teks tautan => href, di dalam unsur itu
     */
    private function tautanDi(string $html, string $unsur): array
    {
        $hasil = [];

        foreach ($this->xpath($html)->query($unsur.'//a') as $tautan) {
            $this->assertInstanceOf(DOMElement::class, $tautan);
            $hasil[trim($tautan->textContent)] = $tautan->getAttribute('href');
        }

        return $hasil;
    }

    /**
     * @return array<string, string> judul kartu => href
     */
    private function kartuAkses(string $html): array
    {
        $xpath = $this->xpath($html);
        $hasil = [];

        foreach ($xpath->query('//*[@id="akses-cepat"]//a') as $kartu) {
            $this->assertInstanceOf(DOMElement::class, $kartu);
            $judul = $xpath->query('.//strong', $kartu)->item(0);
            $hasil[trim((string) $judul?->textContent)] = $kartu->getAttribute('href');
        }

        return $hasil;
    }

    private function teks(string $html, string $unsur = '//body'): string
    {
        $simpul = $this->xpath($html)->query($unsur)->item(0);

        return $simpul instanceof DOMNode ? $simpul->textContent : '';
    }

    private function meta(string $html, string $properti): ?string
    {
        $nilai = $this->xpath($html)->query('//meta[@property="'.$properti.'"]/@content')->item(0);

        return $nilai?->nodeValue;
    }

    private function assertJangkarBersasaran(string $html): void
    {
        $xpath = $this->xpath($html);

        foreach ($xpath->query('//a[starts-with(@href, "#")]/@href') as $href) {
            $id = substr((string) $href->nodeValue, 1);
            $this->assertSame(1, $xpath->query('//*[@id="'.$id.'"]')->length, "Tautan #{$id} tidak punya sasaran.");
        }
    }

    /**
     * @param  array<string, ?string>  $nilai
     */
    private function aturSekolah(array $nilai): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->fill($nilai);
        $pengaturan->save();
        $this->lupakanPengaturan();
    }

    /**
     * @param  array<string, mixed>  $nilai
     */
    private function setel(array $nilai): void
    {
        $pengaturan = app(PengaturanHalamanDepan::class);
        $pengaturan->fill($nilai);
        $pengaturan->save();
        $this->lupakanPengaturan();
    }

    private function aturBukuTamu(bool $dibuka): void
    {
        $pengaturan = app(PengaturanBukuTamu::class);
        $pengaturan->formulir_dibuka = $dibuka;
        $pengaturan->save();
        $this->lupakanPengaturan();
    }

    private function lupakanPengaturan(): void
    {
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PengaturanHalamanDepan::class);
        app()->forgetInstance(PengaturanBukuTamu::class);
        app()->forgetInstance(PengaturanSekolahService::class);
    }
}
