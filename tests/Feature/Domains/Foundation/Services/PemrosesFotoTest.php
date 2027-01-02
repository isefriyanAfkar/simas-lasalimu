<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Services\FotoTidakSah;
use App\Domains\Foundation\Services\PemrosesFoto;
use Closure;
use finfo;
use GdImage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PemrosesFoto menerima foto JPG, PNG, atau WebP dari HP dan menghasilkan
 * JPEG baru: diputar menurut Orientation EXIF, dikecilkan sampai sisi
 * terpanjangnya 1280 px (tidak diperbesar), latar transparan menjadi
 * putih, dan tanpa metadata apa pun (EXIF termasuk GPS dan merek kamera,
 * komentar, dan segmen APP lain kecuali JFIF).
 *
 * Foto uji dibuat dengan GD: empat warna per kuadran (kiri atas merah,
 * kanan atas hijau, kiri bawah biru, kanan bawah kuning), 80 × 40 px.
 * EXIF-nya dirakit di sini (Orientation, Make "KameraRahasia", GPS
 * lintang 5° 30'), ditambah komentar "Lokasi rumah Andi".
 */
class PemrosesFotoTest extends TestCase
{
    /**
     * Orientation EXIF => ukuran hasil dan warna di kiri atas dan kanan atas
     * setelah diputar.
     *
     * @return array<string, array{int, int, int, string, string}>
     */
    public static function orientasi(): array
    {
        return [
            '1 tegak' => [1, 80, 40, 'merah', 'hijau'],
            '2 cermin mendatar' => [2, 80, 40, 'hijau', 'merah'],
            '3 putar 180' => [3, 80, 40, 'kuning', 'biru'],
            '4 cermin tegak' => [4, 80, 40, 'biru', 'kuning'],
            '5 transpos' => [5, 40, 80, 'merah', 'biru'],
            '6 putar 90 searah jarum jam' => [6, 40, 80, 'biru', 'merah'],
            '7 transversal' => [7, 40, 80, 'kuning', 'hijau'],
            '8 putar 90 berlawanan jarum jam' => [8, 40, 80, 'hijau', 'kuning'],
        ];
    }

    #[DataProvider('orientasi')]
    public function test_foto_diputar_menurut_exif_dan_semua_metadata_dibuang(int $orientasi, int $lebar, int $tinggi, string $kiriAtas, string $kananAtas): void
    {
        $masuk = $this->denganMetadata($this->jpegEmpatWarna(80, 40), $orientasi);
        $exifMasuk = exif_read_data('data://image/jpeg;base64,'.base64_encode($masuk));
        $this->assertSame($orientasi, $exifMasuk['Orientation'] ?? null, 'fixture');
        $this->assertSame('KameraRahasia', $exifMasuk['Make'] ?? null, 'fixture');
        $this->assertArrayHasKey('GPSLatitude', $exifMasuk, 'fixture');

        $hasil = app(PemrosesFoto::class)->proses($masuk);

        $gambar = imagecreatefromstring($hasil);
        $this->assertInstanceOf(GdImage::class, $gambar);
        $this->assertSame([$lebar, $tinggi], [imagesx($gambar), imagesy($gambar)]);
        $this->assertSame($kiriAtas, $this->warna($gambar, intdiv($lebar, 4), intdiv($tinggi, 4)));
        $this->assertSame($kananAtas, $this->warna($gambar, intdiv($lebar * 3, 4), intdiv($tinggi, 4)));
        $this->assertTanpaMetadata($hasil);
    }

    /**
     * @return array<string, array{int, int, int, int}>
     */
    public static function ukuran(): array
    {
        return [
            'mendatar besar' => [3000, 1000, 1280, 427],
            'tegak besar' => [1000, 3000, 427, 1280],
            'tepat 1280' => [1280, 960, 1280, 960],
            'kecil tidak diperbesar' => [400, 300, 400, 300],
        ];
    }

    #[DataProvider('ukuran')]
    public function test_sisi_terpanjang_paling_banyak_1280_px(int $lebar, int $tinggi, int $lebarHasil, int $tinggiHasil): void
    {
        $gambar = imagecreatefromstring(app(PemrosesFoto::class)->proses($this->jpegEmpatWarna($lebar, $tinggi)));

        $this->assertInstanceOf(GdImage::class, $gambar);
        $this->assertSame([$lebarHasil, $tinggiHasil], [imagesx($gambar), imagesy($gambar)]);
    }

    /**
     * Foto HP yang lebih besar dari 1280 px dikecilkan dulu baru diputar;
     * keempat sudutnya harus tetap di tempat yang benar (tegak, tidak
     * tercermin).
     *
     * @return array<string, array{int, int, int, list<string>}>
     */
    public static function orientasiFotoBesar(): array
    {
        return [
            '3 putar 180' => [3, 1280, 853, ['kuning', 'biru', 'hijau', 'merah']],
            '6 putar 90 searah jarum jam' => [6, 853, 1280, ['biru', 'merah', 'kuning', 'hijau']],
            '8 putar 90 berlawanan jarum jam' => [8, 853, 1280, ['hijau', 'kuning', 'merah', 'biru']],
        ];
    }

    /**
     * @param  list<string>  $sudut  kiri atas, kanan atas, kiri bawah, kanan bawah
     */
    #[DataProvider('orientasiFotoBesar')]
    public function test_foto_besar_dari_hp_tegak_dan_tidak_tercermin(int $orientasi, int $lebar, int $tinggi, array $sudut): void
    {
        $masuk = $this->denganMetadata($this->jpegEmpatWarna(3000, 2000), $orientasi);

        $gambar = imagecreatefromstring(app(PemrosesFoto::class)->proses($masuk));

        $this->assertInstanceOf(GdImage::class, $gambar);
        $this->assertSame([$lebar, $tinggi], [imagesx($gambar), imagesy($gambar)]);
        $this->assertSame($sudut, [
            $this->warna($gambar, 20, 20),
            $this->warna($gambar, $lebar - 21, 20),
            $this->warna($gambar, 20, $tinggi - 21),
            $this->warna($gambar, $lebar - 21, $tinggi - 21),
        ]);
    }

    /**
     * Foto 3000 × 2000 memakan sekitar 23 MB saat dibuka. Memutarnya sebelum
     * dikecilkan butuh dua salinan ukuran penuh; foto 40 MP lalu melewati
     * memory_limit 256 MB dan berakhir sebagai galat fatal.
     */
    public function test_foto_yang_perlu_diputar_tidak_disalin_dua_kali_dalam_ukuran_penuh(): void
    {
        $masuk = $this->denganMetadata($this->jpegEmpatWarna(3000, 2000), 6);
        $pemroses = app(PemrosesFoto::class);

        memory_reset_peak_usage();
        $sebelum = memory_get_usage();
        $hasil = $pemroses->proses($masuk);
        $tambahan = memory_get_peak_usage() - $sebelum;

        $this->assertLessThan(40 * 1024 * 1024, $tambahan, sprintf('memori tambahan %.0f MB', $tambahan / 1048576));
        $this->assertSame([853, 1280], array_slice((array) getimagesizefromstring($hasil), 0, 2));
    }

    public function test_png_transparan_menjadi_jpeg_berlatar_putih_dan_webp_diterima(): void
    {
        $png = imagecreatetruecolor(40, 40);
        imagesavealpha($png, true);
        imagefill($png, 0, 0, imagecolorallocatealpha($png, 0, 0, 0, 127));
        imagefilledrectangle($png, 20, 0, 39, 39, imagecolorallocate($png, 0, 0, 255));
        ob_start();
        imagepng($png);
        $hasil = app(PemrosesFoto::class)->proses((string) ob_get_clean());

        $this->assertSame('image/jpeg', (new finfo(FILEINFO_MIME_TYPE))->buffer($hasil));
        $gambar = imagecreatefromstring($hasil);
        $this->assertInstanceOf(GdImage::class, $gambar);
        $this->assertSame('putih', $this->warna($gambar, 5, 20));
        $this->assertSame('biru', $this->warna($gambar, 30, 20));
        $this->assertTanpaMetadata($hasil);

        $webp = imagecreatetruecolor(30, 10);
        imagefill($webp, 0, 0, imagecolorallocate($webp, 255, 0, 0));
        ob_start();
        imagewebp($webp);
        $hasil = app(PemrosesFoto::class)->proses((string) ob_get_clean());

        $this->assertSame('image/jpeg', (new finfo(FILEINFO_MIME_TYPE))->buffer($hasil));
        $this->assertTanpaMetadata($hasil);
    }

    /**
     * @return array<string, array{Closure(): string, string}>
     */
    public static function tidakSah(): array
    {
        return [
            'teks' => [fn (): string => 'bukan foto', 'Foto harus berupa JPG, PNG, atau WebP.'],
            'GIF' => [function (): string {
                ob_start();
                imagegif(imagecreatetruecolor(4, 4));

                return (string) ob_get_clean();
            }, 'Foto harus berupa JPG, PNG, atau WebP.'],
            'lebih dari 15 MB' => [fn (): string => str_repeat('a', 15 * 1024 * 1024 + 1), 'Foto terlalu besar. Batasnya 15 MB.'],
            'resolusi lebih dari 40 megapiksel' => [fn (): string => self::kepalaPng(10000, 5000), 'Resolusi foto terlalu besar. Paling besar 40 megapiksel.'],
            'JPEG terpotong' => [fn (): string => "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00", 'Foto tidak bisa dibaca. Ambil atau pilih foto lagi.'],
        ];
    }

    /**
     * @param  Closure(): string  $isi
     */
    #[DataProvider('tidakSah')]
    public function test_foto_yang_tidak_sah_ditolak_dengan_pesan(Closure $isi, string $pesan): void
    {
        $this->expectException(FotoTidakSah::class);
        $this->expectExceptionMessage($pesan);

        app(PemrosesFoto::class)->proses($isi());
    }

    private function assertTanpaMetadata(string $jpeg): void
    {
        $penanda = $this->penandaSegmen($jpeg);

        foreach ($penanda as $satu) {
            $this->assertFalse(($satu >= 0xE1 && $satu <= 0xEF) || $satu === 0xFE, sprintf('segmen 0x%02X tersisa', $satu));
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($jpeg));
        $this->assertIsArray($exif);
        $this->assertArrayNotHasKey('Orientation', $exif);
        $this->assertArrayNotHasKey('Make', $exif);
        $this->assertArrayNotHasKey('GPSLatitude', $exif);
        $this->assertArrayNotHasKey('COMMENT', $exif);
        $this->assertStringNotContainsString('KameraRahasia', $jpeg);
        $this->assertStringNotContainsString('Lokasi rumah', $jpeg);
        $this->assertStringNotContainsString('gd-jpeg', $jpeg);
    }

    /**
     * Penanda segmen JPEG sebelum data gambar (SOS).
     *
     * @return list<int>
     */
    private function penandaSegmen(string $jpeg): array
    {
        $this->assertSame("\xFF\xD8", substr($jpeg, 0, 2));
        $hasil = [];
        $posisi = 2;

        while ($posisi + 4 <= strlen($jpeg)) {
            $this->assertSame("\xFF", $jpeg[$posisi]);
            $penanda = ord($jpeg[$posisi + 1]);

            if ($penanda === 0xDA) {
                break;
            }

            $hasil[] = $penanda;
            $posisi += 2 + unpack('n', substr($jpeg, $posisi + 2, 2))[1];
        }

        return $hasil;
    }

    private function jpegEmpatWarna(int $lebar, int $tinggi): string
    {
        $gambar = imagecreatetruecolor($lebar, $tinggi);
        $tengahX = intdiv($lebar, 2);
        $tengahY = intdiv($tinggi, 2);
        imagefilledrectangle($gambar, 0, 0, $tengahX - 1, $tengahY - 1, imagecolorallocate($gambar, 255, 0, 0));
        imagefilledrectangle($gambar, $tengahX, 0, $lebar - 1, $tengahY - 1, imagecolorallocate($gambar, 0, 255, 0));
        imagefilledrectangle($gambar, 0, $tengahY, $tengahX - 1, $tinggi - 1, imagecolorallocate($gambar, 0, 0, 255));
        imagefilledrectangle($gambar, $tengahX, $tengahY, $lebar - 1, $tinggi - 1, imagecolorallocate($gambar, 255, 255, 0));
        ob_start();
        imagejpeg($gambar, null, 95);

        return (string) ob_get_clean();
    }

    /**
     * Menyisipkan EXIF (Orientation, Make, GPS) dan komentar sesudah SOI.
     */
    private function denganMetadata(string $jpeg, int $orientasi): string
    {
        $merek = "KameraRahasia\0";
        $tiff = 'II'.pack('v', 42).pack('V', 8)
            .pack('v', 3)
            .pack('vvVV', 0x010F, 2, strlen($merek), 50)
            .pack('vvVvv', 0x0112, 3, 1, $orientasi, 0)
            .pack('vvVV', 0x8825, 4, 1, 64)
            .pack('V', 0)
            .$merek
            .pack('v', 1)
            .pack('vvVV', 0x0002, 5, 3, 82)
            .pack('V', 0)
            .pack('VVVVVV', 5, 1, 30, 1, 0, 1);
        $app1 = "Exif\0\0".$tiff;
        $komentar = 'Lokasi rumah Andi';

        return "\xFF\xD8"
            ."\xFF\xE1".pack('n', strlen($app1) + 2).$app1
            ."\xFF\xFE".pack('n', strlen($komentar) + 2).$komentar
            .substr($jpeg, 2);
    }

    /**
     * Awal berkas PNG (tanda tangan dan IHDR) dengan ukuran yang disebut,
     * tanpa data gambar.
     */
    private static function kepalaPng(int $lebar, int $tinggi): string
    {
        $ihdr = 'IHDR'.pack('NNCCCCC', $lebar, $tinggi, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));
    }

    private function warna(GdImage $gambar, int $x, int $y): string
    {
        $nilai = imagecolorat($gambar, $x, $y);
        $rgb = [($nilai >> 16) & 0xFF, ($nilai >> 8) & 0xFF, $nilai & 0xFF];
        $acuan = ['merah' => [255, 0, 0], 'hijau' => [0, 255, 0], 'biru' => [0, 0, 255], 'kuning' => [255, 255, 0], 'putih' => [255, 255, 255], 'hitam' => [0, 0, 0]];
        $jarak = array_map(fn (array $satu): int => array_sum(array_map(fn (int $a, int $b): int => ($a - $b) ** 2, $satu, $rgb)), $acuan);
        asort($jarak);

        return (string) array_key_first($jarak);
    }
}
