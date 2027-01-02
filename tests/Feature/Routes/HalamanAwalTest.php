<?php

namespace Tests\Feature\Routes;

use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanBukuTamu;
use App\Domains\Foundation\Settings\PengaturanHalamanDepan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\HalamanDepan\Services\StatistikSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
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

    public function test_slide_pertama_tanpa_isian_memakai_nama_sekolah_dan_ilustrasi(): void
    {
        $html = $this->halaman();

        $this->assertSame(
            [['judul' => 'SMA Negeri Uji', 'foto' => null, 'ilustrasi' => true, 'tombol' => ['Lihat layanan' => '#layanan']]],
            $this->slide($html),
        );
        $this->assertSame(1, $this->xpath($html)->query('//h1')->length);
        $this->assertStringNotContainsString('id="profil"', $html);
        $this->assertStringNotContainsString('id="pendaftaran"', $html);
    }

    public function test_slide_operator_tampil_hanya_yang_berjudul(): void
    {
        $this->setel([
            'slide1_judul' => 'Selamat datang', 'slide1_teks' => 'Teks pertama',
            'slide2_judul' => 'Slide kedua', 'slide2_tombol_teks' => 'Buka formulir', 'slide2_tombol_tautan' => 'https://sekolah.sch.id/form',
            'slide3_teks' => 'Teks tanpa judul',
        ]);

        $html = $this->halaman();

        $this->assertSame(['Selamat datang', 'Slide kedua'], array_column($this->slide($html), 'judul'));
        $this->assertSame(['Buka formulir' => 'https://sekolah.sch.id/form'], $this->slide($html)[1]['tombol']);
        $this->assertSame('Selamat datang', $this->teks($html, '//h1'));
        $this->assertStringContainsString('Teks pertama', $this->teks($html));
        $this->assertStringNotContainsString('Teks tanpa judul', $this->teks($html));
    }

    public function test_foto_slide_berketerangan_dan_hanya_yang_pertama_dimuat_langsung(): void
    {
        Storage::disk('public')->put('halaman-depan/satu.jpg', 'isi');
        Storage::disk('public')->put('halaman-depan/dua.jpg', 'isi');
        $this->setel([
            'slide1_judul' => 'Satu', 'slide1_foto' => 'halaman-depan/satu.jpg', 'slide1_foto_keterangan' => 'Gedung sekolah',
            'slide2_judul' => 'Dua', 'slide2_foto' => 'halaman-depan/dua.jpg', 'slide2_foto_keterangan' => 'Siswa berbaris',
            'slide3_judul' => 'Tiga', 'slide3_foto' => 'halaman-depan/hilang.jpg', 'slide3_foto_keterangan' => 'Hilang',
        ]);

        $html = $this->halaman();
        $foto = [];

        foreach ($this->xpath($html)->query('//section[contains(@class, "hero")]//img') as $gambar) {
            $this->assertInstanceOf(DOMElement::class, $gambar);
            $foto[] = [$gambar->getAttribute('src'), $gambar->getAttribute('alt'), $gambar->getAttribute('loading')];
        }

        $disk = Storage::disk('public');
        $this->assertSame([
            [$disk->url('halaman-depan/satu.jpg'), 'Gedung sekolah', 'eager'],
            [$disk->url('halaman-depan/dua.jpg'), 'Siswa berbaris', 'lazy'],
        ], $foto);
        $this->assertSame([false, false, false], array_column($this->slide($html), 'ilustrasi'));
        // WhatsApp hanya memuat gambar pratinjau dari alamat lengkap.
        $this->assertSame(url('/storage/halaman-depan/satu.jpg'), $this->meta($html, 'og:image'));
    }

    public function test_pendaftaran_tampil_dan_hilang_bersamaan_menurut_statusnya(): void
    {
        $tanpa = function (string $html): void {
            $this->assertNotContains('Pendaftaran siswa baru', array_column($this->slide($html), 'judul'));
            $this->assertArrayNotHasKey('Pendaftaran', $this->tautanDi($html, '//header'));
            $this->assertArrayNotHasKey('Pendaftaran siswa baru', $this->kartuAkses($html));
            $this->assertSame(['Lihat layanan' => '#layanan'], $this->slide($html)[0]['tombol']);
            $this->assertJangkarBersasaran($html);
        };

        $this->setel(['pendaftaran_tanggal_mulai' => '2027-06-01', 'pendaftaran_tanggal_selesai' => '2027-06-30', 'pendaftaran_keterangan' => 'Bawa rapor asli.', 'pendaftaran_tautan' => 'https://sekolah.sch.id/daftar']);
        $mati = $this->halaman();
        $tanpa($mati);
        $this->assertStringNotContainsString('id="pendaftaran"', $mati);

        $this->setel(['pendaftaran_diaktifkan' => true]);

        foreach (['2027-01-02 09:00:00' => 'Dibuka 1 Juni 2027', '2027-06-15 09:00:00' => 'Dibuka sampai 30 Juni 2027'] as $jam => $status) {
            $this->travelTo($jam);
            $html = $this->halaman();

            $this->assertContains('Pendaftaran siswa baru', array_column($this->slide($html), 'judul'), $status);
            $this->assertSame(['Info pendaftaran' => '#pendaftaran'], $this->slide($html)[0]['tombol']);
            $this->assertSame('#pendaftaran', $this->tautanDi($html, '//header')['Pendaftaran']);
            $this->assertSame('#pendaftaran', $this->kartuAkses($html)['Pendaftaran siswa baru']);

            $bagian = $this->teks($html, '//*[@id="pendaftaran"]');
            $this->assertStringContainsString($status, $bagian);
            $this->assertStringContainsString('Bawa rapor asli.', $bagian);
            $this->assertStringContainsString('href="https://sekolah.sch.id/daftar"', $html);
            $this->assertJangkarBersasaran($html);
        }

        $this->travelTo('2027-07-01 09:00:00');
        $ditutup = $this->halaman();
        $tanpa($ditutup);
        $this->assertStringContainsString('Sudah ditutup', $this->teks($ditutup, '//*[@id="pendaftaran"]'));
        $this->assertStringNotContainsString('Bawa rapor asli.', $ditutup);
        $this->assertStringNotContainsString('https://sekolah.sch.id/daftar', $ditutup);
    }

    public function test_sambutan_memuat_nama_kepala_sekolah_dan_hilang_bila_kepala_sekolah_berganti(): void
    {
        $kepala = Ptk::factory()->create();
        Storage::disk('public')->put('halaman-depan/kepsek.jpg', 'isi');
        $this->setel([
            'sambutan_teks' => "Paragraf satu.\n\nParagraf dua.", 'sambutan_teks_kepsek_ptk_id' => (int) $kepala->getKey(),
            'sambutan_foto' => 'halaman-depan/kepsek.jpg', 'sambutan_foto_kepsek_ptk_id' => (int) $kepala->getKey(),
        ]);

        $this->assertStringNotContainsString('Paragraf satu.', $this->halaman());

        $this->aturSekolah(['kepala_sekolah_ptk_id' => (int) $kepala->getKey()]);
        $html = $this->halaman();
        $bagian = $this->teks($html, '//*[@id="profil"]');

        foreach (['Sambutan kepala sekolah', "Paragraf satu.\n\nParagraf dua.", $kepala->nama_lengkap, 'Kepala SMA Negeri Uji'] as $ada) {
            $this->assertStringContainsString($ada, $bagian);
        }

        $this->assertStringContainsString(Storage::disk('public')->url('halaman-depan/kepsek.jpg'), $html);
        $this->assertSame('#profil', $this->tautanDi($html, '//header')['Profil']);
        $this->assertSame('Paragraf satu. Paragraf dua.', $this->meta($html, 'og:description'));

        $this->aturSekolah(['kepala_sekolah_ptk_id' => (int) Ptk::factory()->create()->getKey()]);
        $berganti = $this->halaman();

        $this->assertStringNotContainsString('Paragraf satu.', $berganti);
        $this->assertStringNotContainsString('halaman-depan/kepsek.jpg', $berganti);
        $this->assertStringNotContainsString($kepala->user->name, $berganti);
    }

    public function test_statistik_hilang_bila_nol_dan_tetap_tampil_tanpa_sambutan(): void
    {
        $this->assertStringNotContainsString('id="profil"', $this->halaman());

        Siswa::factory()->count(2)->create();
        Cache::forget(StatistikSekolah::KUNCI_CACHE);
        $html = $this->halaman();
        $angka = $this->teks($html, '//*[@id="profil"]');

        $this->assertMatchesRegularExpression('/siswa\s*2/', $angka);
        $this->assertStringNotContainsString('guru', $angka);
        $this->assertStringNotContainsString('Sambutan kepala sekolah', $angka);
        $this->assertSame('#profil', $this->tautanDi($html, '//header')['Profil']);
    }

    public function test_tetap_terbuka_bila_statistik_gagal_dihitung(): void
    {
        Exceptions::fake();
        Cache::shouldReceive('remember')->andThrow(new RuntimeException('cache gagal'));

        $this->get('/')->assertOk()->assertSee('Layanan digital')->assertDontSee('id="profil"', false);

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_satu_slide_tampil_tanpa_kendali_dan_tanpa_skrip(): void
    {
        $xpath = $this->xpath($this->halaman());

        $this->assertSame(0, $xpath->query('//section[contains(@class, "hero")]//button')->length);
        $this->assertSame(0, $xpath->query('//script')->length);
    }

    public function test_beberapa_slide_berkendali_yang_tersembunyi_tanpa_javascript(): void
    {
        $this->setel(['slide2_judul' => 'Kedua', 'slide3_judul' => 'Ketiga']);

        $html = $this->halaman();
        $xpath = $this->xpath($html);
        $tombol = [];

        foreach ($xpath->query('//section[contains(@class, "hero")]//*[@class="kendali"][@hidden]//button') as $satu) {
            $this->assertInstanceOf(DOMElement::class, $satu);
            $this->assertSame('button', $satu->getAttribute('type'));
            $tombol[] = $satu->getAttribute('aria-label') ?: trim($satu->textContent);
        }

        $this->assertSame(['Slide sebelumnya', 'Slide berikutnya', 'Slide 1', 'Slide 2', 'Slide 3', 'Jeda'], $tombol);
        $this->assertSame(1, $xpath->query('//script')->length);
        // Isi setiap slide ada di halaman, bukan dibentuk oleh skrip.
        $this->assertSame(['SMA Negeri Uji', 'Kedua', 'Ketiga'], array_column($this->slide($html), 'judul'));
    }

    /**
     * @return list<array{judul: string, foto: ?string, ilustrasi: bool, tombol: array<string, string>}>
     */
    private function slide(string $html): array
    {
        $xpath = $this->xpath($html);
        $hasil = [];

        foreach ($xpath->query('//section[contains(@class, "hero")]//*[contains(concat(" ", @class, " "), " slide ")]') as $slide) {
            $tombol = [];

            foreach ($xpath->query('.//a', $slide) as $tautan) {
                $this->assertInstanceOf(DOMElement::class, $tautan);
                $tombol[trim($tautan->textContent)] = $tautan->getAttribute('href');
            }

            $hasil[] = [
                'judul' => trim((string) $xpath->query('.//h1|.//h2', $slide)->item(0)?->textContent),
                'foto' => $xpath->query('.//img/@src', $slide)->item(0)?->nodeValue,
                'ilustrasi' => $xpath->query('.//*[local-name() = "svg"]', $slide)->length > 0,
                'tombol' => $tombol,
            ];
        }

        return $hasil;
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
