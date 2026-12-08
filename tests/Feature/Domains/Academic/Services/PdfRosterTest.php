<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\KertasCetak;
use App\Domains\Academic\Services\IsiCetakRoster;
use App\Domains\Academic\Services\PdfRoster;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PdfRoster menggambar IsiCetakRoster dengan templat cetak/roster lewat
 * dompdf, di kertas F4 atau A4 mendatar, dan mencatat halaman setiap
 * bagian yang ditandai (hari, legenda akhir, tanda tangan). Roster
 * panjang: 15 rombel dan 3 kolom Pilihan, 5 hari x 9 jam = 45 slot, sel
 * Pilihan sampai tiga baris, 45 guru di legenda.
 */
class PdfRosterTest extends TestCase
{
    /**
     * @return array<string, array{KertasCetak, float, float}>
     */
    public static function kertas(): array
    {
        return [
            'F4' => [KertasCetak::F4, 935.43, 609.45],
            'A4' => [KertasCetak::A4, 841.89, 595.28],
        ];
    }

    #[DataProvider('kertas')]
    public function test_pdf_terbentuk_di_kertas_mendatar(KertasCetak $kertas, float $lebar, float $tinggi): void
    {
        $hasil = app(PdfRoster::class)->buat($this->rosterPanjang(), $kertas);

        $this->assertStringStartsWith('%PDF-', $hasil->isi);
        $this->assertSame(1, preg_match('/\/MediaBox \[0(?:\.0+)? 0(?:\.0+)? ([\d.]+) ([\d.]+)\]/', $hasil->isi, $ukuran));
        $this->assertEqualsWithDelta($lebar, (float) $ukuran[1], 0.5);
        $this->assertEqualsWithDelta($tinggi, (float) $ukuran[2], 0.5);
        $this->assertGreaterThanOrEqual(2, $hasil->jumlahHalaman);
    }

    /**
     * Panjang daftar guru yang menaruh blok akhir di sekitar batas halaman
     * (diukur dengan templat sekarang, huruf kisi 8,5 pt di F4 dan 7,5 pt
     * di A4: legenda dan tanda tangan yang dipisah mulai terpotong pada
     * 135 guru di kedua kertas), ditambah panjang biasa 45. Ukur ulang
     * kalau templat berubah banyak.
     *
     * @return array<string, array{KertasCetak, list<int>}>
     */
    public static function batasHalaman(): array
    {
        return [
            'F4' => [KertasCetak::F4, [45, 105, 135, 165]],
            'A4' => [KertasCetak::A4, [45, 105, 135, 165]],
        ];
    }

    /**
     * Halaman yang memuat tanda tangan (sampai NIP) juga memuat bagian
     * akhir legenda: keduanya tidak pernah terpisah, juga saat blok akhir
     * jatuh di batas halaman.
     *
     * @param  list<int>  $daftarJumlahGuru
     */
    #[DataProvider('batasHalaman')]
    public function test_tanda_tangan_satu_halaman_dengan_bagian_akhir_legenda(KertasCetak $kertas, array $daftarJumlahGuru): void
    {
        foreach ($daftarJumlahGuru as $jumlahGuru) {
            $hasil = app(PdfRoster::class)->buat($this->rosterPanjang($jumlahGuru), $kertas);

            $this->assertCount(1, $hasil->halaman['tanda-tangan'], "{$jumlahGuru} guru");
            $this->assertSame($hasil->halaman['tanda-tangan'], $hasil->halaman['legenda-akhir'], "{$jumlahGuru} guru");
            $this->assertSame($hasil->halaman['tanda-tangan'], $hasil->halaman['legenda-mapel'] ?? [], "{$jumlahGuru} guru");
            $this->assertSame([$hasil->jumlahHalaman], $hasil->halaman['tanda-tangan'], "{$jumlahGuru} guru");
        }
    }

    /**
     * @return array<string, array{KertasCetak}>
     */
    public static function jenisKertas(): array
    {
        return ['F4' => [KertasCetak::F4], 'A4' => [KertasCetak::A4]];
    }

    /**
     * Roster ditempel di dinding: setiap hari utuh dalam satu halaman.
     */
    #[DataProvider('jenisKertas')]
    public function test_setiap_hari_utuh_dalam_satu_halaman(KertasCetak $kertas): void
    {
        $hasil = app(PdfRoster::class)->buat($this->rosterPanjang(), $kertas);

        foreach (['hari-0', 'hari-1', 'hari-2', 'hari-3', 'hari-4'] as $penanda) {
            $this->assertCount(1, $hasil->halaman[$penanda] ?? [], "{$penanda} tersebar di halaman ".implode(', ', $hasil->halaman[$penanda] ?? []));
        }
    }

    /**
     * Ukuran huruf kisi sebesar mungkin selama isi sel terpanjang muat di
     * lebar kolomnya, antara 6 dan 11 pt: 9 rombel (12 kolom) lebih besar
     * dari 15 rombel (18 kolom). Hari tetap utuh dalam satu halaman.
     */
    #[DataProvider('jenisKertas')]
    public function test_huruf_kisi_menyesuaikan_jumlah_kolom_rombel(KertasCetak $kertas): void
    {
        $sembilan = app(PdfRoster::class)->buat($this->rosterPanjang(rombelPerTingkat: 3), $kertas);
        $limaBelas = app(PdfRoster::class)->buat($this->rosterPanjang(rombelPerTingkat: 5), $kertas);

        $this->assertGreaterThan($limaBelas->ukuranHuruf, $sembilan->ukuranHuruf);

        foreach ([$sembilan, $limaBelas] as $hasil) {
            $this->assertGreaterThanOrEqual(PdfRoster::UKURAN_HURUF_MIN, $hasil->ukuranHuruf);
            $this->assertLessThanOrEqual(PdfRoster::UKURAN_HURUF_MAKS, $hasil->ukuranHuruf);

            foreach (['hari-0', 'hari-1', 'hari-2', 'hari-3', 'hari-4'] as $penanda) {
                $this->assertCount(1, $hasil->halaman[$penanda] ?? [], "{$penanda} tersebar di halaman ".implode(', ', $hasil->halaman[$penanda] ?? []));
            }
        }

        $this->assertSame([6.0, 11.0], [PdfRoster::UKURAN_HURUF_MIN, PdfRoster::UKURAN_HURUF_MAKS]);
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
            $hasil = app(PdfRoster::class)->buat($this->rosterPanjang(logoKiri: $kiri, logoKanan: $kanan), KertasCetak::F4);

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

        (new PdfRoster(batasDetik: 0.0))->buat($this->rosterPanjang(), KertasCetak::F4);
    }

    public function test_memori_tidak_cukup_membuat_cetak_ditolak_dengan_pesan(): void
    {
        $this->expectException(PelanggaranAturanAkademik::class);
        $this->expectExceptionMessage('Memori server tidak cukup untuk membuat PDF roster. Hubungi admin.');

        (new PdfRoster(batasMemori: 1))->buat($this->rosterPanjang(), KertasCetak::F4);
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
        (new PdfRoster(folderFont: $folder))->buat($this->rosterPanjang(), KertasCetak::A4);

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

    private function rosterPanjang(int $jumlahGuru = 45, int $rombelPerTingkat = 5, ?string $logoKiri = null, ?string $logoKanan = null): IsiCetakRoster
    {
        $mapel = ['MTK', 'BIN', 'ENG', 'FIS', 'KIM', 'BIO', 'EKO', 'GEO', 'SOS', 'SEJ', 'PPKN', 'PAI', 'PJOK', 'SBD', 'PKWU', 'INF', 'BK', 'BJP', 'MTKL', 'SEJI'];
        $penandaRombel = array_slice(['A', 'B', 'C', 'D', 'E'], 0, $rombelPerTingkat);
        $kolom = [];

        foreach (['X', 'XI', 'XII'] as $tingkat) {
            $kolom[] = ['tingkat' => "Kelas {$tingkat}", 'kolom' => [...array_map(fn (string $penanda): string => "{$tingkat}-{$penanda}", $penandaRombel), "Pilihan {$tingkat}"]];
        }

        $hari = [];

        foreach (['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat'] as $h => $nama) {
            $baris = $nama === 'Senin' ? [['jenis' => 'pemisah', 'teks' => 'Upacara 06.30–07.15']] : [];

            for ($jam = 1; $jam <= 9; $jam++) {
                if ($jam === 5) {
                    $baris[] = ['jenis' => 'pemisah', 'teks' => 'Istirahat 10.15–10.30'];
                }

                $sel = [];

                foreach ([0, 1, 2] as $t) {
                    foreach (array_keys($penandaRombel) as $r) {
                        $nomor = $h * 100 + $jam * 10 + $t * 5 + $r;
                        $sel[] = $nomor % 9 === 0 ? ['isi' => [], 'mc' => true] : ['isi' => [$mapel[$nomor % 20].' '.($nomor % 45 + 1)], 'mc' => false];
                    }

                    $sel[] = ['isi' => ($h + $jam + $t) % 3 === 0 ? ['BIO 2·14', 'FIS 1·7', 'EKO 3·22'] : [], 'mc' => false];
                }

                $baris[] = ['jenis' => 'jam', 'jam' => (string) $jam, 'waktu' => '07.00–07.45', 'sel' => $sel];
            }

            $hari[] = ['nama' => $nama, 'baris' => $baris];
        }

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
            kolom: $kolom,
            hari: $hari,
            mapel: array_combine($mapel, array_map(fn (string $kode): string => "Mata Pelajaran {$kode}", $mapel)),
            guru: $guru,
            tandaTangan: ['tempat' => 'Lasalimu', 'tanggal' => '7 Desember 2026', 'jabatan' => 'Kepala Sekolah', 'nama' => 'Dra. Hafida, S.Pd.', 'nip' => '197001011995122001'],
        );
    }
}
