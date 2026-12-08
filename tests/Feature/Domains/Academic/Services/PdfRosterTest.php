<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\KertasCetak;
use App\Domains\Academic\Services\IsiCetakRoster;
use App\Domains\Academic\Services\PdfRoster;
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
     * (diukur dengan templat sekarang: di F4 legenda dan tanda tangan yang
     * dipisah mulai terpotong pada 255 guru, di A4 pada 525), ditambah
     * panjang biasa 45.
     *
     * @return array<string, array{KertasCetak, list<int>}>
     */
    public static function batasHalaman(): array
    {
        return [
            'F4' => [KertasCetak::F4, [45, 225, 255, 285]],
            'A4' => [KertasCetak::A4, [45, 495, 525, 555]],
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

    private function rosterPanjang(int $jumlahGuru = 45): IsiCetakRoster
    {
        $mapel = ['MTK', 'BIN', 'ENG', 'FIS', 'KIM', 'BIO', 'EKO', 'GEO', 'SOS', 'SEJ', 'PPKN', 'PAI', 'PJOK', 'SBD', 'PKWU', 'INF', 'BK', 'BJP', 'MTKL', 'SEJI'];
        $kolom = [];

        foreach (['X', 'XI', 'XII'] as $tingkat) {
            $kolom[] = ['tingkat' => "Kelas {$tingkat}", 'kolom' => [...array_map(fn (string $penanda): string => "{$tingkat}-{$penanda}", ['A', 'B', 'C', 'D', 'E']), "Pilihan {$tingkat}"]];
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
                    foreach ([0, 1, 2, 3, 4] as $r) {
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
                'logo_kiri' => null,
                'logo_kanan' => null,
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
