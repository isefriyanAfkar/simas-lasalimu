<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Console\Contoh\ContohRosterKertas;
use App\Domains\Academic\Enums\KertasCetak;
use App\Domains\Academic\Services\IsiCetakRoster;
use App\Domains\Academic\Services\PdfRoster;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PetakRoster;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as Tampilan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PdfRoster menggambar IsiCetakRoster dengan templat cetak/roster lewat
 * dompdf: seminggu satu tabel, huruf terbesar yang membuat seminggu muat
 * satu halaman (paling kecil 6 pt); kalau di 6 pt tetap tidak muat,
 * dipecah per hari utuh. Roster sekolah: tiruan roster kertas sekolah
 * dari ContohRosterKertas, 9 rombel (X, XI, XII masing-masing tiga),
 * 6 hari, moving class XI dan XII (tiga kelompok per jam), P5 hari Sabtu,
 * 25 guru bernama rekaan, 21 kode huruf pelajaran ditambah P5.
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
     * digandakan) dipecah per hari utuh dengan satu ukuran huruf untuk
     * semua halaman, lebih besar dari 6 pt karena setiap hari masih muat
     * satu halaman: setiap hari di tepat satu halaman, judul kolom diulang
     * di setiap halaman tabel, dan kode mapel, kode guru, tanda tangan,
     * serta keterangan selalu bersama di satu halaman, juga dengan daftar
     * guru panjang.
     */
    public function test_tidak_muat_di_enam_pt_dipecah_per_hari_utuh(): void
    {
        foreach ([25, 90] as $jumlahGuru) {
            $hasil = app(PdfRoster::class)->buat($this->rosterSekolah(ulangBaris: 2, jumlahGuru: $jumlahGuru), KertasCetak::F4Tegak);

            $this->assertTrue($hasil->dipecah, "{$jumlahGuru} guru");
            $this->assertGreaterThan(6.0, $hasil->ukuranHuruf, "{$jumlahGuru} guru");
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
     * lebih dari satu halaman, roster langsung dipecah per hari: tidak ada
     * gambar yang diulang dengan ukuran huruf dan mode yang sama.
     */
    public function test_gambar_enam_pt_tidak_diulang(): void
    {
        $gambar = [];
        View::composer('cetak.roster', function (Tampilan $view) use (&$gambar): void {
            $gambar[] = $view->getData()['ukuranHuruf'].($view->getData()['pecah'] ? ' pecah' : '');
        });

        $hasil = app(PdfRoster::class)->buat($this->rosterSekolah(ulangBaris: 2, kelompokPanjang: 'WWWWWWA (2)'), KertasCetak::F4Tegak);

        $this->assertTrue($hasil->dipecah);
        $this->assertSame('6', $gambar[0]);
        $this->assertSame(array_values(array_unique($gambar)), $gambar);
    }

    /**
     * Waktu yang habis sesudah ukuran huruf yang membuat seminggu muat satu
     * halaman ditemukan tidak menolak cetak: hasil itu yang dipakai. Jam
     * palsu habis saat gambar ketiga; gambar kedua (6 pt) sudah satu
     * halaman.
     */
    public function test_waktu_habis_sesudah_ukuran_yang_muat_ditemukan_memakai_hasil_itu(): void
    {
        $gambar = 0;
        View::composer('cetak.roster', function () use (&$gambar): void {
            $gambar++;
        });

        $hasil = (new PdfRoster(jam: function () use (&$gambar): float {
            return $gambar >= 3 ? 1000.0 : 0.0;
        }))->buat($this->rosterSekolah(), KertasCetak::F4Tegak);

        $this->assertSame(3, $gambar);
        $this->assertSame(1, $hasil->jumlahHalaman);
        $this->assertFalse($hasil->dipecah);
        $this->assertSame(6.0, $hasil->ukuranHuruf);
    }

    /**
     * Judul tingkat yang tidak muat satu baris di kolomnya ("KELAS XII"
     * di atas satu rombel, di samping 12 rombel kelas X) ditulis dua baris
     * dan ukuran huruf diturunkan kalau perlu, sehingga tabel tidak melewati
     * margin kanan: lebar baris judul kolom paling banyak ruang di dalam
     * margin F4 tegak (215 mm − 2 × 7 mm = 569,77 pt).
     */
    public function test_judul_tingkat_yang_tidak_muat_ditulis_dua_baris_tanpa_melewati_margin(): void
    {
        $hasil = app(PdfRoster::class)->buat($this->rosterDuaTingkat(12, 1), KertasCetak::F4Tegak);

        $this->assertSame(1, $hasil->jumlahHalaman);
        $this->assertLessThanOrEqual(569.77, $hasil->ukuran['judul-kolom']['lebar'] ?? INF);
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
     * Tiruan roster kertas sekolah dari ContohRosterKertas (tiruan yang
     * sama dengan simas:contoh-cetak-roster).
     */
    /**
     * Roster sehari dengan dua tingkat: X dengan $rombelX rombel dan XII
     * dengan $rombelXii rombel, delapan jam, setiap sel "A1".
     */
    private function rosterDuaTingkat(int $rombelX, int $rombelXii): IsiCetakRoster
    {
        $tingkatKolom = [...array_fill(0, $rombelX, 0), ...array_fill(0, $rombelXii, 1)];
        $sel = array_fill(0, $rombelX + $rombelXii, ['pelajaran' => ['A1'], 'kegiatan' => null, 'mc' => false]);
        $baris = array_map(fn (string $jam): array => ['jenis' => 'jam', 'jam' => $jam, 'pukul' => '07.00–07.45', 'sel' => $sel, 'kelompok' => []], ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII']);

        return new IsiCetakRoster(
            kop: ['logo_kiri' => null, 'logo_kanan' => null, 'baris' => [], 'nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'keterangan' => ''],
            judul: 'ROSTER PELAJARAN',
            subjudul: 'Semester Ganjil 2026/2027',
            guru: [1 => 'Guru Satu, S.Pd.'],
            tandaTangan: ['tempat' => 'Lasalimu', 'tanggal' => '7 Desember 2026', 'jabatan' => 'Kepala Sekolah', 'nama' => 'Guru Satu, S.Pd.', 'nip' => null],
            tingkat: [
                ['nama' => 'X', 'rombel' => array_map(fn (int $nomor): string => "X-{$nomor}", range(1, $rombelX))],
                ['nama' => 'XII', 'rombel' => array_map(fn (int $nomor): string => "XII-{$nomor}", range(1, $rombelXii))],
            ],
            minggu: [['nama' => 'Senin', 'baris' => app(PetakRoster::class)->hari($tingkatKolom, $baris)]],
            kodeMapel: ['A' => 'Pendidikan Agama'],
            keterangan: [],
        );
    }

    private function rosterSekolah(int $ulangBaris = 1, int $ulangKolom = 1, int $jumlahGuru = 25, ?string $logoKiri = null, ?string $logoKanan = null, string $kelompokPanjang = 'JER 1 (2)'): IsiCetakRoster
    {
        return app(ContohRosterKertas::class)->isi($ulangBaris, $ulangKolom, $jumlahGuru, $logoKiri, $logoKanan, $kelompokPanjang);
    }
}
