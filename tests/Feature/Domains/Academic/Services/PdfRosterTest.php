<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\KertasCetak;
use App\Domains\Academic\Services\IsiCetakRoster;
use App\Domains\Academic\Services\PdfRoster;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PetakRoster;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PdfRoster menggambar IsiCetakRoster dengan templat cetak/roster lewat
 * dompdf: seminggu satu tabel, huruf terbesar yang membuat seminggu muat
 * satu halaman (paling kecil 6 pt); kalau di 6 pt tetap tidak muat,
 * dipecah per hari utuh. Roster sekolah: tiruan roster kertas sekolah,
 * 9 rombel (X, XI, XII masing-masing tiga), 6 hari, moving class XI dan
 * XII (tiga kelompok per jam), P5 hari Sabtu, 25 guru, 21 kode huruf
 * pelajaran ditambah P5.
 */
class PdfRosterTest extends TestCase
{
    /**
     * @return array<string, array{KertasCetak, float, float}>
     */
    public static function kertas(): array
    {
        return [
            'F4 tegak' => [KertasCetak::F4Tegak, 609.45, 935.43],
            'A4 tegak' => [KertasCetak::A4Tegak, 595.28, 841.89],
            'F4 mendatar' => [KertasCetak::F4Mendatar, 935.43, 609.45],
            'A4 mendatar' => [KertasCetak::A4Mendatar, 841.89, 595.28],
        ];
    }

    #[DataProvider('kertas')]
    public function test_pdf_terbentuk_di_kertas_pilihan(KertasCetak $kertas, float $lebar, float $tinggi): void
    {
        $hasil = app(PdfRoster::class)->buat($this->rosterSekolah(), $kertas);

        $this->assertStringStartsWith('%PDF-', $hasil->isi);
        $this->assertSame(1, preg_match('/\/MediaBox \[0(?:\.0+)? 0(?:\.0+)? ([\d.]+) ([\d.]+)\]/', $hasil->isi, $ukuran));
        $this->assertEqualsWithDelta($lebar, (float) $ukuran[1], 0.5);
        $this->assertEqualsWithDelta($tinggi, (float) $ukuran[2], 0.5);
    }

    public function test_pilihan_kertas_urut_tegak_dulu_dengan_ukurannya(): void
    {
        $this->assertSame([
            'f4-tegak' => 'F4 tegak (215 × 330 mm)',
            'a4-tegak' => 'A4 tegak (210 × 297 mm)',
            'f4-mendatar' => 'F4 mendatar (330 × 215 mm)',
            'a4-mendatar' => 'A4 mendatar (297 × 210 mm)',
        ], KertasCetak::options());
    }

    /**
     * Ukuran huruf hasil ukur dengan templat sekarang: huruf terbesar
     * (kelipatan 0,25 pt) yang membuat seminggu muat satu halaman.
     *
     * @return array<string, array{KertasCetak, float}>
     */
    public static function sekolahSatuHalaman(): array
    {
        return [
            'F4 tegak' => [KertasCetak::F4Tegak, 7.25],
            'A4 tegak' => [KertasCetak::A4Tegak, 6.75],
        ];
    }

    /**
     * Roster sekolah 9 rombel di kertas tegak: seminggu satu halaman, satu
     * tabel (tidak dipecah), legenda, tanda tangan, dan keterangan di
     * halaman yang sama.
     */
    #[DataProvider('sekolahSatuHalaman')]
    public function test_roster_sembilan_rombel_seminggu_satu_halaman(KertasCetak $kertas, float $ukuranHuruf): void
    {
        $hasil = app(PdfRoster::class)->buat($this->rosterSekolah(), $kertas);

        $this->assertSame(1, $hasil->jumlahHalaman);
        $this->assertFalse($hasil->dipecah);
        $this->assertSame($ukuranHuruf, $hasil->ukuranHuruf);

        foreach (['hari-0', 'hari-1', 'hari-2', 'hari-3', 'hari-4', 'hari-5', 'legenda', 'kode-guru', 'tanda-tangan', 'keterangan'] as $penanda) {
            $this->assertSame([1], $hasil->halaman[$penanda] ?? [], $penanda);
        }
    }

    /**
     * Yang tetap tidak muat satu halaman di 6 pt (baris setiap hari
     * digandakan) dipecah per hari utuh: setiap hari di tepat satu
     * halaman, judul kolom diulang di setiap halaman tabel, dan kode mapel,
     * kode guru, tanda tangan, serta keterangan selalu bersama di satu
     * halaman, juga dengan daftar guru panjang.
     */
    public function test_tidak_muat_di_enam_pt_dipecah_per_hari_utuh(): void
    {
        foreach ([25, 90] as $jumlahGuru) {
            $hasil = app(PdfRoster::class)->buat($this->rosterSekolah(ulangBaris: 2, jumlahGuru: $jumlahGuru), KertasCetak::F4Tegak);

            $this->assertTrue($hasil->dipecah, "{$jumlahGuru} guru");
            $this->assertSame(6.0, $hasil->ukuranHuruf, "{$jumlahGuru} guru");
            $this->assertGreaterThan(1, $hasil->jumlahHalaman, "{$jumlahGuru} guru");
            $halamanHari = [];

            foreach (['hari-0', 'hari-1', 'hari-2', 'hari-3', 'hari-4', 'hari-5'] as $penanda) {
                $this->assertCount(1, $hasil->halaman[$penanda] ?? [], "{$penanda} tersebar di halaman ".implode(', ', $hasil->halaman[$penanda] ?? []));
                $halamanHari[] = $hasil->halaman[$penanda][0];
            }

            $this->assertSame(array_values(array_unique($halamanHari)), $hasil->halaman['judul-kolom'] ?? [], "{$jumlahGuru} guru");
            $this->assertCount(1, $hasil->halaman['tanda-tangan'] ?? [], "{$jumlahGuru} guru");

            foreach (['legenda', 'kode-guru', 'keterangan'] as $penanda) {
                $this->assertSame($hasil->halaman['tanda-tangan'], $hasil->halaman[$penanda] ?? [], "{$penanda}, {$jumlahGuru} guru");
            }
        }
    }

    /**
     * Kertas yang terlalu sempit untuk kolom rombelnya, bahkan di 6 pt
     * dengan label kelompok dua baris (27 rombel di kertas tegak), disebut
     * dengan alasannya, dan cetak di kertas itu ditolak.
     */
    public function test_kertas_terlalu_sempit_disebut_dan_ditolak(): void
    {
        $lebar = $this->rosterSekolah(ulangKolom: 3);

        $this->assertSame([
            'f4-tegak' => 'F4 tegak: terlalu lebar untuk 27 rombel',
            'a4-tegak' => 'A4 tegak: terlalu lebar untuk 27 rombel',
        ], app(PdfRoster::class)->alasanTidakMuat($lebar));
        $this->assertSame([], app(PdfRoster::class)->alasanTidakMuat($this->rosterSekolah()));

        $this->expectException(PelanggaranAturanAkademik::class);
        $this->expectExceptionMessage('F4 tegak: terlalu lebar untuk 27 rombel. Pilih kertas lain.');

        app(PdfRoster::class)->buat($lebar, KertasCetak::F4Tegak);
    }

    /**
     * Penyebab kertas tidak muat yang sebenarnya disebut: label kelompok
     * terpanjang yang tidak muat di kolom rombel, bukan jumlah rombel.
     */
    public function test_alasan_menyebut_label_yang_terlalu_panjang(): void
    {
        $label = 'BAHASA DAN SASTRA INGGRIS LANJUTAN (2)';

        $this->assertSame([
            'f4-tegak' => 'F4 tegak: label "BAHASA DAN SASTRA INGGRIS LANJUTAN (2)" terlalu panjang untuk kolom rombel',
            'a4-tegak' => 'A4 tegak: label "BAHASA DAN SASTRA INGGRIS LANJUTAN (2)" terlalu panjang untuk kolom rombel',
            'f4-mendatar' => 'F4 mendatar: label "BAHASA DAN SASTRA INGGRIS LANJUTAN (2)" terlalu panjang untuk kolom rombel',
            'a4-mendatar' => 'A4 mendatar: label "BAHASA DAN SASTRA INGGRIS LANJUTAN (2)" terlalu panjang untuk kolom rombel',
        ], app(PdfRoster::class)->alasanTidakMuat($this->rosterSekolah(kelompokPanjang: $label)));
    }

    /**
     * Kalau ukuran huruf terbesar yang muat lebar sudah 6 pt dan hasilnya
     * lebih dari satu halaman, roster langsung dipecah per hari: gambar 6 pt
     * tidak diulang (dua kali menggambar, bukan tiga).
     */
    public function test_gambar_enam_pt_tidak_diulang(): void
    {
        $gambar = 0;
        View::composer('cetak.roster', function () use (&$gambar): void {
            $gambar++;
        });

        $hasil = app(PdfRoster::class)->buat($this->rosterSekolah(ulangBaris: 2, kelompokPanjang: 'WWWWWWA (2)'), KertasCetak::F4Tegak);

        $this->assertTrue($hasil->dipecah);
        $this->assertSame(6.0, $hasil->ukuranHuruf);
        $this->assertSame(2, $gambar);
    }

    /**
     * Sel Kegiatan yang juga memuat kelompok (semua kolom tingkatnya
     * Kegiatan) tetap mencetak kode Kegiatan-nya, di atas kelompok.
     */
    public function test_sel_kegiatan_yang_memuat_kelompok_tetap_mencetak_kodenya(): void
    {
        $p5 = ['pelajaran' => [], 'kegiatan' => 'P5', 'mc' => false];
        $isi = $this->rosterSekolah();
        $isi = new IsiCetakRoster(
            kop: $isi->kop,
            judul: $isi->judul,
            subjudul: $isi->subjudul,
            guru: $isi->guru,
            tandaTangan: $isi->tandaTangan,
            tingkat: [['nama' => 'X', 'rombel' => ['X-A', 'X-B', 'X-C']]],
            minggu: [['nama' => 'Senin', 'baris' => app(PetakRoster::class)->hari([0, 0, 0], [
                ['jenis' => 'jam', 'jam' => 'I', 'pukul' => '07.00–07.45', 'sel' => [$p5, $p5, $p5], 'kelompok' => [0 => ['BIO 1 (25)']]],
            ])]],
            kodeMapel: ['P5' => 'Projek Penguatan Profil Pelajar Pancasila'],
            keterangan: [['jenis' => 'kelompok', 'tingkat' => 0], ['jenis' => 'kegiatan', 'tingkat' => 0]],
        );

        $html = view('cetak.roster', [
            'isi' => $isi,
            'logoKiri' => null,
            'logoKanan' => null,
            'ukuranHuruf' => 8.0,
            'lebar' => ['hari' => 12.0, 'jam' => 12.0, 'pukul' => 40.0, 'kelas' => 60.0, 'kanan' => 127.56],
            'duaBaris' => false,
            'pecah' => false,
        ])->render();

        $this->assertMatchesRegularExpression('/<td[^>]*>\s*P5<br>BIO 1 \(25\)\s*<\/td>/', $html);
    }

    /**
     * Logo PNG bertransparansi dan JPG sungguhan tercetak sebagai gambar,
     * di kiri (instansi) maupun kanan (sekolah), transparansi PNG tetap ada,
     * dan ukurannya dibatasi templat (paling lebar 20 mm, paling tinggi
     * 18 mm), juga untuk gambar yang sangat lebar atau sangat tinggi.
     */
    public function test_logo_png_transparan_dan_jpg_tercetak_dengan_ukuran_terbatas(): void
    {
        $folder = $this->folderSementara();
        $png = $this->gambarPng("{$folder}/instansi.png", 1200, 300);
        $jpg = $this->gambarJpg("{$folder}/sekolah.jpg", 400, 900);

        foreach ([[$png, $jpg], [$jpg, $png]] as [$kiri, $kanan]) {
            $hasil = app(PdfRoster::class)->buat($this->rosterSekolah(logoKiri: $kiri, logoKanan: $kanan), KertasCetak::F4Tegak);

            $this->assertStringContainsString('/SMask', $hasil->isi);
            $this->assertStringContainsString('/DCTDecode', $hasil->isi);

            foreach (['logo-kiri', 'logo-kanan'] as $penanda) {
                $this->assertArrayHasKey($penanda, $hasil->ukuran);
                $this->assertGreaterThan(5.0, $hasil->ukuran[$penanda]['lebar'], $penanda);
                $this->assertLessThanOrEqual(56.7 + 0.5, $hasil->ukuran[$penanda]['lebar'], $penanda);
                $this->assertLessThanOrEqual(51.0 + 0.5, $hasil->ukuran[$penanda]['tinggi'], $penanda);
            }
        }
    }

    public function test_waktu_habis_membuat_cetak_ditolak_dengan_pesan(): void
    {
        $this->expectException(PelanggaranAturanAkademik::class);
        $this->expectExceptionMessage('Waktu membuat PDF roster habis. Coba lagi beberapa saat lagi; kalau tetap gagal, hubungi admin.');

        (new PdfRoster(batasDetik: 0.0))->buat($this->rosterSekolah(), KertasCetak::F4Tegak);
    }

    public function test_memori_tidak_cukup_membuat_cetak_ditolak_dengan_pesan(): void
    {
        $this->expectException(PelanggaranAturanAkademik::class);
        $this->expectExceptionMessage('Memori server tidak cukup untuk membuat PDF roster. Hubungi admin.');

        (new PdfRoster(batasMemori: 1))->buat($this->rosterSekolah(), KertasCetak::F4Tegak);
    }

    /**
     * Folder font dan cache font dompdf di storage/, bukan vendor/: cache
     * Helvetica ditulis di sana sebagai JSON utuh.
     */
    public function test_folder_dan_cache_font_di_storage(): void
    {
        $opsi = app(PdfRoster::class)->opsi();
        $this->assertSame(storage_path('app/dompdf-font'), $opsi->getFontDir());
        $this->assertSame(storage_path('app/dompdf-font'), $opsi->getFontCache());

        $folder = $this->folderSementara();
        (new PdfRoster(folderFont: $folder))->buat($this->rosterSekolah(), KertasCetak::A4Tegak);

        foreach (['Helvetica', 'Helvetica-Bold'] as $font) {
            $this->assertFileExists("{$folder}/{$font}.afm.json");
            $this->assertIsArray(json_decode((string) file_get_contents("{$folder}/{$font}.afm.json"), true));
        }
    }

    private function folderSementara(): string
    {
        $folder = sys_get_temp_dir().'/pdf-roster-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $this->beforeApplicationDestroyed(fn (): bool => File::deleteDirectory($folder));

        return $folder;
    }

    private function gambarPng(string $path, int $lebar, int $tinggi): string
    {
        $gambar = imagecreatetruecolor($lebar, $tinggi);
        imagesavealpha($gambar, true);
        imagefill($gambar, 0, 0, imagecolorallocatealpha($gambar, 0, 0, 0, 127));
        imagefilledellipse($gambar, intdiv($lebar, 2), intdiv($tinggi, 2), intdiv($lebar, 2), intdiv($tinggi, 2), imagecolorallocatealpha($gambar, 20, 90, 160, 0));
        imagepng($gambar, $path);

        return $path;
    }

    private function gambarJpg(string $path, int $lebar, int $tinggi): string
    {
        $gambar = imagecreatetruecolor($lebar, $tinggi);
        imagefill($gambar, 0, 0, imagecolorallocate($gambar, 200, 30, 30));
        imagejpeg($gambar, $path, 85);

        return $path;
    }

    /**
     * Tiruan roster kertas sekolah. $ulangBaris menggandakan baris setiap
     * hari (roster yang tidak muat satu halaman); $ulangKolom menggandakan
     * rombel setiap tingkat (roster yang terlalu lebar); $kelompokPanjang
     * mengganti label kelompok pertama XI (JER 1 (2)).
     */
    private function rosterSekolah(int $ulangBaris = 1, int $ulangKolom = 1, int $jumlahGuru = 25, ?string $logoKiri = null, ?string $logoKanan = null, string $kelompokPanjang = 'JER 1 (2)'): IsiCetakRoster
    {
        $mc = fn (string ...$label): array => $label;
        $xiA = $mc($kelompokPanjang, 'BIO 2 (25)', 'FIS (14)');
        $xiiA = $mc('GEO 1 (13)', 'EKO 2 (6)', 'BIO 3 (17)');
        $xiB = $mc('BIO 1 (25)', 'JER 2 (2)', 'INDO (9)');
        $xiiB = $mc('FIS 1 (14)', 'KIM (18)', 'SOS (23)');
        $xiC = $mc('EKO (23)', 'SOS (4)', 'BIO 3 (25)');
        $xiiC = $mc('EKO 1 (6)', 'PRA 2 (10)', 'FIS 2 (14)');
        $semuaMc = 'mc mc mc mc mc mc';

        $hari = [
            'Senin' => [
                ['Upacara Bendera', '07.00–08.00'],
                ['I', '08.00–08.45', 'D20 H17 C19 A25 Q1 A8 T S24 D21'],
                ['II', '08.45–09.30', 'D20 H17 C19 A25 Q1 A8 E11 T D21'],
                ['III', '09.30–10.15', 'D20 G14 C19 T J3 O7 E11 Q1 D21'],
                ['Istirahat', '10.15–10.30'],
                ['IV', '10.30–11.15', 'S22 G14 M10 B5 J3 O7 E11 Q1 C9'],
                ['V', '11.15–12.00', 'S22 D20 M10 B5 C19 Q1 S24 E11 C9'],
                ['VI', '12.00–12.45', 'M10 D20 G14 O7 C19 Q1 J3 E11 C9'],
                ['VII', '12.45–13.30', 'M10 D20 G14 O7 C19 T J3 E11 S24'],
                ['Apel Siang', '13.30–13.45'],
            ],
            'Selasa' => [
                ['Apel Pagi', '07.00–07.15'],
                ['I', '07.15–08.00', 'R18 S22 I16 Q1 O7 B5 A8 J3 E11'],
                ['II', '08.00–08.45', 'R18 S22 I16 Q1 O7 B5 A8 J3 E11'],
                ['III', '08.45–09.30', 'I16 O7 A15 C19 B5 D21 C9 A8 E11'],
                ['IV', '09.30–10.15', 'I16 O7 A15 C19 B5 D21 C9 A8 T'],
                ['Istirahat', '10.15–10.30'],
                ['V', '10.30–11.15', 'O7 I16 S22 C19 E24 D21 C9 B5 Q1'],
                ['VI', '11.15–12.00', 'O7 I16 S22 D20 E24 C19 D21 B5 Q1'],
                ['VII', '12.00–12.45', 'L13 R18 B5 D20 E24 C19 D21 O7 J3'],
                ['VIII', '12.45–13.30', 'L13 R18 B5 D20 T C19 D21 O7 J3'],
                ['Apel Siang', '13.30–13.45'],
            ],
            'Rabu' => [
                ['Apel Pagi', '07.00–07.15'],
                ['I', '07.15–08.00', "N23 C19 D20 {$semuaMc}", [1 => $xiA, 2 => $xiiA]],
                ['II', '08.00–08.45', "N23 C19 D20 {$semuaMc}", [1 => $xiA, 2 => $xiiA]],
                ['III', '08.45–09.30', "Q1 C19 D20 {$semuaMc}", [1 => $xiA, 2 => $xiiA]],
                ['IV', '09.30–10.15', "Q1 T L13 {$semuaMc}", [1 => $xiB, 2 => $xiiB]],
                ['Istirahat', '10.15–10.30'],
                ['V', '10.30–11.15', "C19 J3 L13 {$semuaMc}", [1 => $xiB, 2 => $xiiB]],
                ['VI', '11.15–12.00', "C19 J3 T {$semuaMc}", [1 => $xiB, 2 => $xiiB]],
                ['VII', '12.00–12.45', "C19 L13 R18 {$semuaMc}", [1 => $xiC, 2 => $xiiC]],
                ['VIII', '12.45–13.30', "U L13 R18 {$semuaMc}", [1 => $xiC, 2 => $xiiC]],
                ['Apel Siang', '13.30–13.45'],
            ],
            'Kamis' => [
                ['Apel Pagi', '07.00–07.15'],
                ['I', '07.15–08.00', "E11 N23 Q1 {$semuaMc}", [1 => $xiC, 2 => $xiiA]],
                ['II', '08.00–08.45', "E11 N23 Q1 {$semuaMc}", [1 => $xiC, 2 => $xiiA]],
                ['III', '08.45–09.30', "E11 A15 O7 {$semuaMc}", [1 => $xiC, 2 => $xiiA]],
                ['IV', '09.30–10.15', "T A15 O7 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['Istirahat', '10.15–10.30'],
                ['V', '10.30–11.15', "B5 U J3 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['VI', '11.15–12.00', "B5 E11 J3 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['VII', '12.00–12.45', "J3 E11 N23 {$semuaMc}", [1 => $xiB, 2 => $xiiC]],
                ['VIII', '12.45–13.30', "J3 E11 N23 {$semuaMc}", [1 => $xiB, 2 => $xiiC]],
                ['Apel Siang', '13.30–13.45'],
            ],
            'Jumat' => [
                ['Apel Pagi', '06.45–07.00'],
                ['I', '07.00–07.45', 'H17 B5 E11 J3 S15 E24 Q1 D21 A8'],
                ['II', '07.45–08.30', 'H17 B5 E11 J3 A25 E24 Q1 D21 A8'],
                ['III', '08.30–09.15', 'G14 Q1 E11 S15 A25 E24 B5 D21 O7'],
                ['Istirahat', '09.15–09.30'],
                ['IV', '09.30–10.15', 'G14 Q1 U E24 D21 S15 B5 C9 O7'],
                ['V', '10.15–11.00', 'A15 M10 H17 E24 D21 J3 O7 C9 B5'],
                ['VI', '11.00–11.45', 'A15 M10 H17 E24 D21 J3 O7 C9 B5'],
                ['Apel Siang', '11.45–12.00'],
            ],
            'Sabtu' => [
                ['Apel Pagi', '07.00–07.15'],
                ['I', '07.15–08.00', "P5 P5 P5 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['II', '08.00–08.45', "P5 P5 P5 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['III', '08.45–09.30', "P5 P5 P5 {$semuaMc}", [1 => $xiB, 2 => $xiiA]],
                ['IV', '09.30–10.15', "P5 P5 P5 {$semuaMc}", [1 => $xiB, 2 => $xiiA]],
                ['Istirahat', '10.15–10.30'],
                ['V', '10.30–11.15', 'P5 P5 P5 P5 P5 P5 mc mc mc', [2 => $xiiC]],
                ['VI', '11.15–12.00', 'P5 P5 P5 P5 P5 P5 mc mc mc', [2 => $xiiC]],
                ['VII', '12.00–12.45', 'P5 P5 P5 P5 P5 P5 P5 P5 P5'],
                ['VIII', '12.45–13.30', 'P5 P5 P5 P5 P5 P5 P5 P5 P5'],
                ['Apel Siang', '13.30–13.45'],
            ],
        ];

        $tingkatKolom = [];
        $tingkat = [];

        foreach (['X', 'XI', 'XII'] as $nomor => $nama) {
            $rombel = [];

            for ($r = 0; $r < 3 * $ulangKolom; $r++) {
                $rombel[] = "{$nama}-".chr(65 + $r);
                $tingkatKolom[] = $nomor;
            }

            $tingkat[] = ['nama' => $nama, 'rombel' => $rombel];
        }

        $minggu = [];

        foreach ($hari as $namaHari => $daftarBaris) {
            $isiHari = [];

            for ($u = 0; $u < $ulangBaris; $u++) {
                foreach ($daftarBaris as $baris) {
                    if (count($baris) === 2) {
                        $isiHari[] = ['jenis' => 'pemisah', 'label' => $baris[0], 'pukul' => $baris[1]];

                        continue;
                    }

                    $token = explode(' ', $baris[2]);
                    $sel = [];

                    foreach ([0, 1, 2] as $t) {
                        for ($k = 0; $k < 3 * $ulangKolom; $k++) {
                            $satu = $token[$t * 3 + $k % 3];
                            $sel[] = match ($satu) {
                                'mc' => ['pelajaran' => [], 'kegiatan' => null, 'mc' => true],
                                'P5' => ['pelajaran' => [], 'kegiatan' => 'P5', 'mc' => false],
                                default => ['pelajaran' => [$satu], 'kegiatan' => null, 'mc' => false],
                            };
                        }
                    }

                    $isiHari[] = ['jenis' => 'jam', 'jam' => $baris[0], 'pukul' => $baris[1], 'sel' => $sel, 'kelompok' => $baris[3] ?? []];
                }
            }

            $minggu[] = ['nama' => $namaHari, 'baris' => app(PetakRoster::class)->hari($tingkatKolom, $isiHari)];
        }

        $namaMapel = ['Pendidikan Agama', 'PKn', 'Bahasa Indonesia', 'Matematika', 'Bahasa Inggris', 'Matematika (Minat)', 'Fisika', 'Biologi', 'Kimia', 'Sejarah', 'Sejarah Indonesia', 'Geografi', 'Ekonomi', 'Sosiologi', 'Seni Budaya', 'Prakarya dan Kewirausahaan', 'Penjas Orkes', 'Informatika', 'Muatan Lokal', 'BP/BK', 'Perpustakaan'];
        $kodeMapel = [];

        foreach ($namaMapel as $nomor => $nama) {
            $kodeMapel[PetakRoster::huruf($nomor + 1)] = $nama;
        }

        $kodeMapel['P5'] = 'Projek Penguatan Profil Pelajar Pancasila';
        $guru = [];

        for ($g = 1; $g <= $jumlahGuru; $g++) {
            $guru[(string) $g] = "Nama Guru Ke-{$g}, S.Pd.";
        }

        return new IsiCetakRoster(
            kop: [
                'logo_kiri' => $logoKiri,
                'logo_kanan' => $logoKanan,
                'baris' => ['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'],
                'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
                'keterangan' => 'Jl. Pendidikan No. 1 · NPSN 40201234',
            ],
            judul: 'ROSTER PELAJARAN SEMESTER GANJIL TAHUN AJARAN 2026/2027',
            subjudul: 'Berlaku mulai 30 November 2026',
            guru: $guru,
            tandaTangan: ['tempat' => 'Lasalimu', 'tanggal' => '7 Desember 2026', 'jabatan' => 'Kepala Sekolah', 'nama' => 'Dra. Hafida, S.Pd.', 'nip' => '197001011995122001'],
            tingkat: $tingkat,
            minggu: $minggu,
            kodeMapel: $kodeMapel,
            keterangan: [
                ['jenis' => 'kelompok', 'tingkat' => 1],
                ['jenis' => 'kelompok', 'tingkat' => 2],
                ['jenis' => 'kegiatan', 'tingkat' => 0],
                ['jenis' => 'kegiatan', 'tingkat' => 1],
                ['jenis' => 'kegiatan', 'tingkat' => 2],
            ],
        );
    }
}
