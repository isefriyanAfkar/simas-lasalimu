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
 * dompdf, mengikuti roster kertas sekolah: seminggu satu tabel, huruf
 * Helvetica bawaan PDF.
 *
 * - Lebar kolom dihitung dari metrik Helvetica dompdf, tanpa menggambar:
 *   kolom hari, jam, pukul, dan kanan (kode mapel, kode guru, tanda
 *   tangan) sesuai isinya, sisanya dibagi rata ke kolom rombel. Isi sel
 *   terpanjang harus muat di kolomnya. Label kelompok dipecah dua baris
 *   (sebelum "(") hanya kalau tanpa itu kolomnya tidak muat.
 * - Kertas yang kolom rombelnya tidak muat bahkan di UKURAN_HURUF_MIN
 *   dengan label dua baris disebut alasanTidakMuat dengan penyebabnya
 *   (rombel terlalu banyak, atau label yang terlalu panjang), dan cetak di
 *   kertas itu ditolak.
 * - Ukuran huruf: yang terbesar (kelipatan 0,25 pt, sampai
 *   UKURAN_HURUF_MAKS) yang muat lebar dan membuat seminggu muat satu
 *   halaman, dicari dengan menggambar (pencarian biner). Kalau di
 *   UKURAN_HURUF_MIN tetap lebih dari satu halaman, roster dipecah per hari
 *   utuh: setiap hari satu tabel dengan judul kolomnya, lalu kode mapel,
 *   kode guru, tanda tangan, dan keterangan bersama di bawah.
 * - Sumber jarak jauh, PHP, dan JavaScript dimatikan; logo disisipkan
 *   sebagai data URI dari path yang disiapkan DokumenRoster.
 * - Folder font dan cache font di storage/app/dompdf-font, bukan vendor/.
 *   Selama cache Helvetica belum lengkap, pembuatan PDF memegang kunci
 *   berkas, supaya dua proses tidak menulis cache yang sama bersamaan.
 * - Waktu (dihitung sejak buat dipanggil, untuk semua percobaan gambar)
 *   dan memori diperiksa setiap kali sebuah bagian selesai digambar;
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

    private const float LANGKAH = 0.25;

    /**
     * Margin halaman di templat (7 mm), dalam point.
     */
    private const float MARGIN = 19.84;

    /**
     * Lebar kolom kanan (45 mm), dalam point.
     */
    private const float LEBAR_KANAN = 127.56;

    /**
     * Padding kiri-kanan (2 × 0,3 mm) dan garis setiap kolom, yang
     * ditambahkan dompdf di luar lebar kolom, dalam point.
     */
    private const float TAMBAHAN_KOLOM = 2.2;

    /**
     * Kelonggaran isi sel, dalam point.
     */
    private const float LONGGAR = 1.5;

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
     * Kertas yang kolom rombelnya tidak muat bahkan di UKURAN_HURUF_MIN,
     * dengan alasannya, misalnya "F4 tegak: terlalu lebar untuk 27 rombel"
     * atau "F4 tegak: label "BIOLOGI LANJUTAN (25)" terlalu panjang untuk
     * kolom rombel". Dihitung dari metrik, tanpa menggambar.
     *
     * @return array<string, string> nilai kertas => alasan
     */
    public function alasanTidakMuat(IsiCetakRoster $isi): array
    {
        $options = $this->opsi();

        return $this->denganCacheFont($options->getFontCache(), function () use ($isi, $options): array {
            $metrik = (new Dompdf($options))->getFontMetrics();
            $alasan = [];

            foreach (KertasCetak::cases() as $kertas) {
                if ($this->lebar($isi, $kertas, self::UKURAN_HURUF_MIN, true, true, $metrik) === null) {
                    $alasan[$kertas->value] = $this->alasan($isi, $kertas, $metrik);
                }
            }

            return $alasan;
        });
    }

    /**
     * @throws PelanggaranAturanAkademik
     */
    public function buat(IsiCetakRoster $isi, KertasCetak $kertas): HasilPdf
    {
        $options = $this->opsi();

        return $this->denganCacheFont($options->getFontCache(), fn (): HasilPdf => $this->cari($isi, $kertas, $options));
    }

    private function cari(IsiCetakRoster $isi, KertasCetak $kertas, Options $options): HasilPdf
    {
        $mulai = microtime(true);
        $metrik = (new Dompdf($options))->getFontMetrics();
        $satuBaris = $this->terbesarMuatLebar($isi, $kertas, false, $metrik);
        $terbesar = $this->terbesarMuatLebar($isi, $kertas, true, $metrik);

        if ($terbesar === null) {
            throw PelanggaranAturanAkademik::kertasTerlaluSempit($this->alasan($isi, $kertas, $metrik));
        }

        $gambar = fn (float $ukuran, bool $pecah): HasilPdf => $this->gambar($isi, $kertas, $options, $metrik, $mulai, $ukuran, $satuBaris === null || $ukuran > $satuBaris, $pecah);

        $hasil = $gambar($terbesar, false);

        if ($hasil->jumlahHalaman === 1) {
            return $hasil;
        }

        $muat = $terbesar === self::UKURAN_HURUF_MIN ? $hasil : $gambar(self::UKURAN_HURUF_MIN, false);

        if ($muat->jumlahHalaman > 1) {
            return $gambar(self::UKURAN_HURUF_MIN, true);
        }

        $bawah = 0;
        $atas = (int) round(($terbesar - self::UKURAN_HURUF_MIN) / self::LANGKAH);

        while ($atas - $bawah > 1) {
            $tengah = intdiv($bawah + $atas, 2);
            $coba = $gambar(self::UKURAN_HURUF_MIN + $tengah * self::LANGKAH, false);

            if ($coba->jumlahHalaman === 1) {
                $bawah = $tengah;
                $muat = $coba;
            } else {
                $atas = $tengah;
            }
        }

        return $muat;
    }

    private function gambar(IsiCetakRoster $isi, KertasCetak $kertas, Options $options, FontMetrics $metrik, float $mulai, float $ukuranHuruf, bool $duaBaris, bool $pecah): HasilPdf
    {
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

        $dompdf->setPaper($kertas->ukuran());
        $dompdf->loadHtml(view('cetak.roster', [
            'isi' => $isi,
            'logoKiri' => $this->dataUri($isi->kop['logo_kiri']),
            'logoKanan' => $this->dataUri($isi->kop['logo_kanan']),
            'ukuranHuruf' => $ukuranHuruf,
            'lebar' => $this->lebar($isi, $kertas, $ukuranHuruf, $duaBaris, ! $pecah, $metrik) ?? $this->lebar($isi, $kertas, $ukuranHuruf, true, ! $pecah, $metrik, true),
            'duaBaris' => $duaBaris,
            'pecah' => $pecah,
        ])->render());
        $dompdf->render();

        $isiPdf = (string) $dompdf->output();
        $perPenanda = [];

        foreach ($halaman as $penanda => $nomor) {
            $nomor = array_keys($nomor);
            sort($nomor);
            $perPenanda[$penanda] = $nomor;
        }

        return new HasilPdf($isiPdf, $dompdf->getCanvas()->get_page_count(), $perPenanda, $ukuranHuruf, $ukuran, $pecah);
    }

    /**
     * Ukuran huruf terbesar (kelipatan LANGKAH) yang membuat kolom rombel
     * muat di kertas itu dengan kolom kanan, atau null kalau tidak muat
     * bahkan di UKURAN_HURUF_MIN.
     */
    private function terbesarMuatLebar(IsiCetakRoster $isi, KertasCetak $kertas, bool $duaBaris, FontMetrics $metrik): ?float
    {
        for ($ukuran = self::UKURAN_HURUF_MAKS; $ukuran >= self::UKURAN_HURUF_MIN; $ukuran -= self::LANGKAH) {
            if ($this->lebar($isi, $kertas, $ukuran, $duaBaris, true, $metrik) !== null) {
                return $ukuran;
            }
        }

        return null;
    }

    /**
     * Lebar kolom hari, jam, pukul, kelas (setiap rombel), dan kanan dalam
     * point untuk ukuran huruf itu, atau null kalau isi sel terpanjang
     * tidak muat di kolom rombel (kecuali $paksa).
     *
     * @return array{hari: float, jam: float, pukul: float, kelas: float, kanan: float}|null
     */
    private function lebar(IsiCetakRoster $isi, KertasCetak $kertas, float $ukuran, bool $duaBaris, bool $kolomKanan, FontMetrics $metrik, bool $paksa = false): ?array
    {
        $hasil = $this->ukurKolom($isi, $kertas, $ukuran, $duaBaris, $kolomKanan, $metrik);

        return $hasil['penyebab'] !== null && ! $paksa ? null : $hasil['lebar'];
    }

    /**
     * Lebar kolom untuk ukuran huruf itu, dan penyebab kolom rombel tidak
     * muat: null kalau muat; '' kalau isi biasa (nama rombel, "MC", sel
     * pelajaran) pun tidak muat, artinya rombelnya terlalu banyak; selain
     * itu label kelompok atau kode Kegiatan terpanjang yang tidak muat.
     *
     * @return array{lebar: array{hari: float, jam: float, pukul: float, kelas: float, kanan: float}, penyebab: ?string}
     */
    private function ukurKolom(IsiCetakRoster $isi, KertasCetak $kertas, float $ukuran, bool $duaBaris, bool $kolomKanan, FontMetrics $metrik): array
    {
        $biasa = $metrik->getFont('helvetica', 'normal');
        $tebal = $metrik->getFont('helvetica', 'bold');
        $ukur = fn (string $teks, ?string $font, float $huruf = 0.0): float => $teks === '' ? 0.0 : $metrik->getTextWidth($teks, $font, $huruf > 0 ? $huruf : $ukuran);

        $jumlahRombel = 0;
        $isiBiasa = $ukur('MC', $biasa);

        foreach ($isi->tingkat as $tingkat) {
            foreach ($tingkat['rombel'] as $rombel) {
                $jumlahRombel++;
                $isiBiasa = max($isiBiasa, $ukur($rombel, $tebal));
            }
        }

        $jam = $ukur('Jam', $tebal);
        $pukul = $ukur('Pukul', $tebal);
        $label = [];

        foreach ($isi->minggu as $hari) {
            foreach ($hari['baris'] as $baris) {
                $pukul = max($pukul, $ukur($baris['pukul'], $biasa));

                if ($baris['jenis'] !== 'jam') {
                    continue;
                }

                $jam = max($jam, $ukur($baris['jam'], $biasa));

                foreach ($baris['sel'] as $sel) {
                    foreach ($sel['pelajaran'] as $teks) {
                        $isiBiasa = max($isiBiasa, $ukur($teks, $biasa));
                    }

                    foreach ($sel['kelompok'] as $teks) {
                        $bagian = $duaBaris ? explode(' (', $teks) : [$teks];
                        $label[] = [$teks, max(array_map(fn (string $satu): float => $ukur($satu, $biasa), $bagian)), 1];
                    }

                    if ($sel['kegiatan'] !== null) {
                        $label[] = [$sel['kegiatan'], $ukur($sel['kegiatan'], $tebal, $ukuran + 1), $sel['lebar']];
                    }
                }
            }
        }

        $jumlahRombel = max(1, $jumlahRombel);
        $lebarHari = $ukuran * 1.3 + self::LONGGAR;
        $lebarJam = $jam + self::LONGGAR;
        $lebarPukul = $pukul + self::LONGGAR;
        $lebarKanan = $kolomKanan ? self::LEBAR_KANAN : 0.0;
        $ruang = $kertas->ukuran()[2] - 2 * self::MARGIN - ($jumlahRombel + 3 + ($kolomKanan ? 1 : 0)) * self::TAMBAHAN_KOLOM - $lebarHari - $lebarJam - $lebarPukul - $lebarKanan;
        $lebarKelas = $ruang / $jumlahRombel;
        $penyebab = $isiBiasa + self::LONGGAR <= $lebarKelas ? null : '';
        $lebihTerjauh = 0.0;

        foreach ($label as [$teks, $lebarTeks, $kolom]) {
            $lebih = $lebarTeks + self::LONGGAR - ($kolom * $lebarKelas + ($kolom - 1) * self::TAMBAHAN_KOLOM);

            if ($penyebab !== '' && $lebih > $lebihTerjauh) {
                $penyebab = $teks;
                $lebihTerjauh = $lebih;
            }
        }

        return [
            'lebar' => ['hari' => $lebarHari, 'jam' => $lebarJam, 'pukul' => $lebarPukul, 'kelas' => max(0.0, $lebarKelas), 'kanan' => $lebarKanan],
            'penyebab' => $penyebab,
        ];
    }

    /**
     * Alasan kertas tidak muat bahkan di UKURAN_HURUF_MIN dengan label dua
     * baris: rombelnya terlalu banyak, atau label yang terlalu panjang.
     */
    private function alasan(IsiCetakRoster $isi, KertasCetak $kertas, FontMetrics $metrik): string
    {
        $penyebab = $this->ukurKolom($isi, $kertas, self::UKURAN_HURUF_MIN, true, true, $metrik)['penyebab'];

        if ($penyebab !== null && $penyebab !== '') {
            return "{$kertas->nama()}: label \"{$penyebab}\" terlalu panjang untuk kolom rombel";
        }

        $jumlahRombel = array_sum(array_map(fn (array $tingkat): int => count($tingkat['rombel']), $isi->tingkat));

        return "{$kertas->nama()}: terlalu lebar untuk {$jumlahRombel} rombel";
    }

    /**
     * Menjalankan $kerja; selama cache font di $folder belum lengkap,
     * dengan kunci berkas, supaya cache ditulis oleh satu proses saja.
     *
     * @template T
     *
     * @param  Closure(): T  $kerja
     * @return T
     */
    private function denganCacheFont(string $folder, Closure $kerja): mixed
    {
        File::ensureDirectoryExists($folder);
        $lengkap = array_filter(self::FONT, fn (string $font): bool => ! is_file("{$folder}/{$font}.afm.json")) === [];

        if ($lengkap) {
            return $kerja();
        }

        $kunci = fopen("{$folder}/.kunci", 'c');

        if ($kunci === false) {
            return $kerja();
        }

        try {
            flock($kunci, LOCK_EX);

            return $kerja();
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
