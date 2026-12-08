<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\KertasCetak;
use Closure;
use DOMElement;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Frame;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

/**
 * Menggambar IsiCetakRoster menjadi PDF dengan templat cetak.roster lewat
 * dompdf, di kertas F4 atau A4 mendatar, huruf Helvetica bawaan PDF.
 *
 * - Sumber jarak jauh, PHP, dan JavaScript dimatikan; logo disisipkan
 *   sebagai data URI dari path yang disiapkan DokumenRoster.
 * - Ukuran huruf kisi sebesar mungkin, antara UKURAN_HURUF_MIN dan
 *   UKURAN_HURUF_MAKS, selama isi sel terpanjang (diukur dengan metrik
 *   Helvetica dompdf) muat di lebar kolomnya. Di bawah batas bawah, teks
 *   pindah baris, tidak dikecilkan lagi.
 * - Folder font dan cache font di storage/app/dompdf-font, bukan vendor/.
 *   Selama cache Helvetica belum lengkap, pembuatan PDF memegang kunci
 *   berkas, supaya dua proses tidak menulis cache yang sama bersamaan.
 * - Waktu dan memori diperiksa setiap kali sebuah bagian selesai digambar;
 *   melewati batas (bawaannya 25 detik, dan 85% memory_limit) menolak
 *   cetak dengan PelanggaranAturanAkademik, sebelum PHP berhenti dengan
 *   galat fatal.
 * - Halaman dan ukuran setiap unsur bertanda data-penanda dicatat di
 *   HasilPdf.
 */
class PdfRoster
{
    public const float UKURAN_HURUF_MIN = 6.0;

    public const float UKURAN_HURUF_MAKS = 11.0;

    /**
     * Margin halaman di templat (8 mm), dalam point.
     */
    private const float MARGIN = 22.68;

    /**
     * Padding kiri-kanan, garis sel, dan sedikit kelonggaran, dalam point.
     */
    private const float TEPI_SEL = 5.0;

    /**
     * Varian Helvetica yang dipakai templat.
     */
    private const array FONT = ['Helvetica', 'Helvetica-Bold', 'Helvetica-Oblique'];

    public function __construct(
        private ?string $folderFont = null,
        private float $batasDetik = 25.0,
        private ?int $batasMemori = null,
    ) {}

    public function opsi(): Options
    {
        $folder = $this->folderFont ?? storage_path('app/dompdf-font');

        $options = new Options;
        $options->setDefaultFont('Helvetica');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setFontDir($folder);
        $options->setFontCache($folder);

        return $options;
    }

    /**
     * @throws PelanggaranAturanAkademik
     */
    public function buat(IsiCetakRoster $isi, KertasCetak $kertas): HasilPdf
    {
        $options = $this->opsi();

        return $this->denganCacheFont($options->getFontCache(), fn (): HasilPdf => $this->gambar($isi, $kertas, $options));
    }

    private function gambar(IsiCetakRoster $isi, KertasCetak $kertas, Options $options): HasilPdf
    {
        $mulai = microtime(true);
        $batasMemori = $this->batasMemori ?? self::batasMemoriBawaan();
        $halaman = [];
        $ukuran = [];

        $dompdf = new Dompdf($options);
        $dompdf->setCallbacks([['event' => 'end_frame', 'f' => function (Frame $frame, Canvas $canvas) use (&$halaman, &$ukuran, $mulai, $batasMemori): void {
            if (microtime(true) - $mulai >= $this->batasDetik) {
                throw PelanggaranAturanAkademik::waktuCetakHabis();
            }

            if ($batasMemori !== null && memory_get_usage(true) >= $batasMemori) {
                throw PelanggaranAturanAkademik::memoriCetakTidakCukup();
            }

            $node = $frame->get_node();

            if (! $node instanceof DOMElement || $node->getAttribute('data-penanda') === '') {
                return;
            }

            $penanda = $node->getAttribute('data-penanda');
            $kotak = $frame->get_border_box();
            $halaman[$penanda][$canvas->get_page_number()] = true;
            $ukuran[$penanda] = [
                'lebar' => max($ukuran[$penanda]['lebar'] ?? 0.0, (float) $kotak['w']),
                'tinggi' => max($ukuran[$penanda]['tinggi'] ?? 0.0, (float) $kotak['h']),
            ];
        }]]);

        [$ukuranHuruf, $lebarJam] = $this->ukuranHuruf($isi, $kertas, $dompdf->getFontMetrics());

        $dompdf->setPaper($kertas->ukuran());
        $dompdf->loadHtml(view('cetak.roster', [
            'isi' => $isi,
            'logoKiri' => $this->dataUri($isi->kop['logo_kiri']),
            'logoKanan' => $this->dataUri($isi->kop['logo_kanan']),
            'ukuranHuruf' => $ukuranHuruf,
            'lebarJam' => $lebarJam,
        ])->render());
        $dompdf->render();

        $isiPdf = (string) $dompdf->output();
        $perPenanda = [];

        foreach ($halaman as $penanda => $nomor) {
            $nomor = array_keys($nomor);
            sort($nomor);
            $perPenanda[$penanda] = $nomor;
        }

        return new HasilPdf($isiPdf, $dompdf->getCanvas()->get_page_count(), $perPenanda, $ukuranHuruf, $ukuran);
    }

    /**
     * Ukuran huruf kisi terbesar (kelipatan 0,25 pt) yang membuat isi sel
     * dan kepala kolom terpanjang muat di lebar kolom, dan lebar kolom jam
     * untuk ukuran itu, dalam point.
     *
     * @return array{0: float, 1: float}
     */
    private function ukuranHuruf(IsiCetakRoster $isi, KertasCetak $kertas, FontMetrics $metrik): array
    {
        $biasa = $metrik->getFont('helvetica', 'normal');
        $tebal = $metrik->getFont('helvetica', 'bold');
        $lebar = fn (string $teks, ?string $font): float => $teks === '' ? 0.0 : $metrik->getTextWidth($teks, $font, 1.0);

        $isiTerpanjang = $lebar('MC', $biasa);
        $jamTerpanjang = $lebar('Jam', $tebal);
        $jumlahKolom = 0;

        foreach ($isi->kolom as $tingkat) {
            foreach ($tingkat['kolom'] as $nama) {
                $isiTerpanjang = max($isiTerpanjang, $lebar($nama, $tebal));
                $jumlahKolom++;
            }
        }

        foreach ($isi->hari as $hari) {
            foreach ($hari['baris'] as $baris) {
                if ($baris['jenis'] !== 'jam') {
                    continue;
                }

                $jamTerpanjang = max($jamTerpanjang, $lebar($baris['jam'], $tebal), $lebar($baris['waktu'], $tebal));

                foreach ($baris['sel'] as $sel) {
                    foreach ($sel['isi'] as $teks) {
                        $isiTerpanjang = max($isiTerpanjang, $lebar($teks, $biasa));
                    }
                }
            }
        }

        $ruang = $kertas->ukuran()[2] - 2 * self::MARGIN;
        $jumlahKolom = max(1, $jumlahKolom);

        for ($ukuran = self::UKURAN_HURUF_MAKS; $ukuran > self::UKURAN_HURUF_MIN; $ukuran -= 0.25) {
            $lebarJam = $jamTerpanjang * $ukuran + self::TEPI_SEL;

            if ($isiTerpanjang * $ukuran + self::TEPI_SEL <= ($ruang - $lebarJam) / $jumlahKolom) {
                return [$ukuran, $lebarJam];
            }
        }

        return [self::UKURAN_HURUF_MIN, $jamTerpanjang * self::UKURAN_HURUF_MIN + self::TEPI_SEL];
    }

    /**
     * Menjalankan $gambar; selama cache font di $folder belum lengkap,
     * dengan kunci berkas, supaya cache ditulis oleh satu proses saja.
     *
     * @param  Closure(): HasilPdf  $gambar
     */
    private function denganCacheFont(string $folder, Closure $gambar): HasilPdf
    {
        File::ensureDirectoryExists($folder);
        $lengkap = array_filter(self::FONT, fn (string $font): bool => ! is_file("{$folder}/{$font}.afm.json")) === [];

        if ($lengkap) {
            return $gambar();
        }

        $kunci = fopen("{$folder}/.kunci", 'c');

        if ($kunci === false) {
            return $gambar();
        }

        try {
            flock($kunci, LOCK_EX);

            return $gambar();
        } finally {
            flock($kunci, LOCK_UN);
            fclose($kunci);
        }
    }

    /**
     * 85% memory_limit dalam byte, atau null kalau tanpa batas.
     */
    private static function batasMemoriBawaan(): ?int
    {
        $nilai = trim((string) ini_get('memory_limit'));

        if ($nilai === '' || $nilai === '-1') {
            return null;
        }

        $angka = (int) $nilai;
        $byte = match (strtolower(substr($nilai, -1))) {
            'g' => $angka * 1024 ** 3,
            'm' => $angka * 1024 ** 2,
            'k' => $angka * 1024,
            default => $angka,
        };

        return $byte > 0 ? (int) ($byte * 0.85) : null;
    }

    private function dataUri(?string $path): ?string
    {
        if ($path === null || ! is_file($path)) {
            return null;
        }

        $mime = mime_content_type($path);

        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return null;
        }

        return "data:{$mime};base64,".base64_encode((string) file_get_contents($path));
    }
}
