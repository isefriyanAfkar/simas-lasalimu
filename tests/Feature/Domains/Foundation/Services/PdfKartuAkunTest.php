<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\KertasKartuAkun;
use App\Domains\Foundation\Services\KartuAkun;
use App\Domains\Foundation\Services\PdfKartuAkun;
use Carbon\CarbonImmutable;
use DOMElement;
use Dompdf\Frame;
use Tests\TestCase;

/**
 * Kartu akun cetak: isi tiap kartu dan jumlah kartu per lembar.
 */
class PdfKartuAkunTest extends TestCase
{
    public function test_kartu_memuat_nama_username_kata_sandi_alamat_qr_dan_batas(): void
    {
        $html = app(PdfKartuAkun::class)->html([
            $this->kartu('Dra. Hafida, S.Pd.', 'hafida', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login'),
            $this->kartu('Budi <b>Santoso</b>', 'budi', 'awan-laut-tebu-29', 'https://simas.sch.id/admin/login'),
        ], KertasKartuAkun::A4);

        foreach (['Dra. Hafida, S.Pd.', 'hafida', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login', 'awan-laut-tebu-29', 'https://simas.sch.id/admin/login', 'Budi &lt;b&gt;Santoso&lt;/b&gt;'] as $isi) {
            $this->assertStringContainsString($isi, $html);
        }

        $this->assertStringNotContainsString('<b>Santoso</b>', $html);
        $this->assertSame(2, substr_count($html, 'Berlaku sampai Kamis, 17 Desember 2026 pukul 10.00'));
        $this->assertSame(2, substr_count($html, 'src="data:image/png;base64,'));
        $this->assertSame(2, substr_count($html, 'Saat pertama masuk, Anda diminta membuat kata sandi sendiri.'));
    }

    public function test_jumlah_lembar_mengikuti_kertas(): void
    {
        $sembilan = array_fill(0, 9, $this->kartu('Guru', 'guru', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login'));

        $this->assertSame(2, substr_count(app(PdfKartuAkun::class)->html($sembilan, KertasKartuAkun::A4), 'data-lembar'));
        $this->assertSame(1, substr_count(app(PdfKartuAkun::class)->html($sembilan, KertasKartuAkun::F4), 'data-lembar'));
        $this->assertSame(1, substr_count(app(PdfKartuAkun::class)->html(array_slice($sembilan, 0, 8), KertasKartuAkun::A4), 'data-lembar'));
    }

    public function test_menghasilkan_pdf(): void
    {
        $pdf = app(PdfKartuAkun::class)->buat([$this->kartu('Guru', 'guru', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login')], KertasKartuAkun::F4);

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    /**
     * Alamat tanpa titik patah (domain sekolah tanpa tanda hubung) tidak
     * boleh melebarkan kartu: QR tetap di dalam kotaknya, dan kotak kartu
     * tetap di dalam kertas.
     */
    public function test_qr_dan_isi_tetap_di_dalam_kotak_kartu_walau_alamat_tak_terpatah(): void
    {
        $alamat = 'https://simas.contohsekolahlasalimukabupatenbuton.sch.id/guru/login';
        $kartu = array_map(
            fn (string $nama): KartuAkun => $this->kartu($nama, 'nurhayati.wk', 'rambutan-zaitun-wortel-88', $alamat),
            ['HAFIDA, S.Pd.,Gr', 'Budi Santoso', 'Dra. Nurhayati Wulandari Kusumawardhani, M.Pd., Gr.', 'Ahmad', 'Siti Aisyah'],
        );

        $lebarKertas = KertasKartuAkun::A4->ukuran()[2];
        $qr = [];
        $kotakKartu = [];

        app(PdfKartuAkun::class)->gambar($kartu, KertasKartuAkun::A4, [[
            'event' => 'end_frame',
            'f' => function (Frame $frame) use (&$qr, &$kotakKartu): void {
                $node = $frame->get_node();

                if (! $node instanceof DOMElement) {
                    return;
                }

                if ($node->nodeName === 'img') {
                    $qr[] = ['gambar' => $frame->get_border_box(), 'kotak' => $this->kotakKartuDari($frame)];
                } elseif ($node->nodeName === 'td' && str_contains($node->getAttribute('class'), 'kartu')) {
                    $kotakKartu[] = $frame->get_border_box();
                }
            },
        ]]);

        $this->assertCount(5, $qr);
        $this->assertCount(5, $kotakKartu);

        foreach ($qr as $satu) {
            $this->assertNotNull($satu['kotak'], 'QR harus berada di dalam sel kartu.');
            $this->assertGreaterThanOrEqual($satu['kotak']['x'], $satu['gambar']['x'], 'QR keluar dari tepi kiri kotak kartu.');
            $this->assertLessThanOrEqual($satu['kotak']['x'] + $satu['kotak']['w'] + 0.5, $satu['gambar']['x'] + $satu['gambar']['w'], 'QR keluar dari tepi kanan kotak kartu.');
        }

        foreach ($kotakKartu as $kotak) {
            $this->assertLessThanOrEqual($lebarKertas, $kotak['x'] + $kotak['w'] + 0.5, 'Kotak kartu keluar dari kertas.');
        }
    }

    /**
     * Label dan nilai pada satu baris memakai huruf seragam, supaya segaris.
     */
    public function test_label_dan_nilai_berhuruf_seragam_dan_segaris(): void
    {
        $baris = [];

        app(PdfKartuAkun::class)->gambar([
            $this->kartu('Guru', 'guru', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login'),
        ], KertasKartuAkun::A4, [[
            'event' => 'end_frame',
            'f' => function (Frame $frame) use (&$baris): void {
                $node = $frame->get_node();

                if (! $node instanceof DOMElement || $node->nodeName !== 'tr') {
                    return;
                }

                $pertama = $node->firstElementChild;

                if (! $pertama instanceof DOMElement || ! str_contains($pertama->getAttribute('class'), 'label')) {
                    return;
                }

                $sel = [];

                foreach ($frame->get_children() as $anak) {
                    $teks = $this->teksPertama($anak);

                    if ($teks !== null) {
                        $sel[] = ['huruf' => $teks->get_style()->font_size, 'y' => $teks->get_position('y')];
                    }
                }

                $baris[] = $sel;
            },
        ]]);

        $this->assertCount(3, $baris);

        foreach ($baris as $sel) {
            $this->assertCount(2, $sel);
            $this->assertEqualsWithDelta($sel[0]['huruf'], $sel[1]['huruf'], 0.01, 'Ukuran huruf label dan nilai harus sama.');
            $this->assertEqualsWithDelta($sel[0]['y'], $sel[1]['y'], 0.5, 'Label dan nilai harus segaris.');
        }
    }

    public function test_kata_sandi_memakai_huruf_monospace(): void
    {
        $html = app(PdfKartuAkun::class)->html([
            $this->kartu('Guru', 'guru', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login'),
        ], KertasKartuAkun::A4);

        $this->assertMatchesRegularExpression('/\.sandi\s*\{[^}]*font-family:\s*[^;}]*(monospace|Mono|Courier)/i', $html);
    }

    /**
     * Cakupan: kartu tidak terbelah antarhalaman; 8 kartu A4 satu halaman,
     * 9 kartu dua halaman, dan 10 kartu F4 satu halaman.
     */
    public function test_jumlah_halaman_pdf_mengikuti_kertas(): void
    {
        $satu = $this->kartu('Guru', 'guru', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login');
        $pdf = app(PdfKartuAkun::class);

        $this->assertSame(1, $pdf->gambar(array_fill(0, 8, $satu), KertasKartuAkun::A4)->getCanvas()->get_page_count());
        $this->assertSame(2, $pdf->gambar(array_fill(0, 9, $satu), KertasKartuAkun::A4)->getCanvas()->get_page_count());
        $this->assertSame(1, $pdf->gambar(array_fill(0, 10, $satu), KertasKartuAkun::F4)->getCanvas()->get_page_count());
    }

    /**
     * @return array{x: float, y: float, w: float, h: float}|null
     */
    private function kotakKartuDari(Frame $frame): ?array
    {
        for ($induk = $frame->get_parent(); $induk !== null; $induk = $induk->get_parent()) {
            $node = $induk->get_node();

            if ($node instanceof DOMElement && $node->nodeName === 'td' && str_contains($node->getAttribute('class'), 'kartu')) {
                return $induk->get_border_box();
            }
        }

        return null;
    }

    private function teksPertama(Frame $frame): ?Frame
    {
        if ($frame->get_node()->nodeType === XML_TEXT_NODE) {
            return trim($frame->get_node()->nodeValue ?? '') === '' ? null : $frame;
        }

        foreach ($frame->get_children() as $anak) {
            $teks = $this->teksPertama($anak);

            if ($teks !== null) {
                return $teks;
            }
        }

        return null;
    }

    private function kartu(string $nama, string $username, string $kataSandi, string $alamat): KartuAkun
    {
        return new KartuAkun($nama, $username, $kataSandi, $alamat, CarbonImmutable::parse('2026-12-17 10:00:00'));
    }
}
