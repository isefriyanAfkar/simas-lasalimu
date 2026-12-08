<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\KertasCetak;
use DOMElement;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\Frame;
use Dompdf\Options;

/**
 * Menggambar IsiCetakRoster menjadi PDF dengan templat cetak.roster lewat
 * dompdf, di kertas F4 atau A4 mendatar, huruf Helvetica bawaan PDF.
 * Sumber jarak jauh dimatikan; logo disisipkan sebagai data URI dari path
 * yang disiapkan DokumenRoster. Halaman setiap unsur bertanda
 * data-penanda dicatat di HasilPdf, supaya hari yang utuh dan tanda tangan
 * yang tidak terpisah dari legenda bisa diperiksa.
 */
class PdfRoster
{
    public function buat(IsiCetakRoster $isi, KertasCetak $kertas): HasilPdf
    {
        $options = new Options;
        $options->setDefaultFont('Helvetica');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);

        $halaman = [];
        $dompdf = new Dompdf($options);
        $dompdf->setCallbacks([['event' => 'end_frame', 'f' => function (Frame $frame, Canvas $canvas) use (&$halaman): void {
            $node = $frame->get_node();

            if ($node instanceof DOMElement && $node->getAttribute('data-penanda') !== '') {
                $halaman[$node->getAttribute('data-penanda')][$canvas->get_page_number()] = true;
            }
        }]]);
        $dompdf->setPaper($kertas->ukuran());
        $dompdf->loadHtml(view('cetak.roster', [
            'isi' => $isi,
            'logoKiri' => $this->dataUri($isi->kop['logo_kiri']),
            'logoKanan' => $this->dataUri($isi->kop['logo_kanan']),
        ])->render());
        $dompdf->render();

        $isiPdf = (string) $dompdf->output();
        $perPenanda = [];

        foreach ($halaman as $penanda => $nomor) {
            $nomor = array_keys($nomor);
            sort($nomor);
            $perPenanda[$penanda] = $nomor;
        }

        return new HasilPdf($isiPdf, $dompdf->getCanvas()->get_page_count(), $perPenanda);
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
