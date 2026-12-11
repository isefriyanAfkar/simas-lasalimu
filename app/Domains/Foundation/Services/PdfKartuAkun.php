<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\KertasKartuAkun;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Menggambar kartu akun (KartuAkun) menjadi PDF dengan templat
 * cetak.kartu-akun lewat dompdf: dua kolom kartu per lembar,
 * KertasKartuAkun::barisPerHalaman baris per lembar. Setiap kartu memuat
 * nama, nama pengguna, kata sandi sementara, alamat masuk beserta QR-nya
 * (PNG, karena dompdf menggambar PNG lebih andal daripada SVG), dan batas
 * berlaku. Sumber jarak jauh, PHP, dan JavaScript di dompdf dimatikan.
 * PDF tidak disimpan di mana pun; pemanggil langsung mengirimkannya.
 */
class PdfKartuAkun
{
    /**
     * Margin halaman di templat (8 mm), dalam mm.
     */
    private const float MARGIN_MM = 8.0;

    /**
     * @param  list<KartuAkun>  $kartu
     */
    public function html(array $kartu, KertasKartuAkun $kertas): string
    {
        $isi = array_map(fn (KartuAkun $satu): array => [
            'kartu' => $satu,
            'qr' => $this->qr($satu->alamatMasuk),
            'berlaku' => $satu->berlakuSampai->locale('id')->translatedFormat('l, j F Y').' pukul '.$satu->berlakuSampai->format('H.i'),
        ], $kartu);

        $lembar = array_map(
            fn (array $kartuLembar): array => array_chunk($kartuLembar, 2),
            array_chunk($isi, $kertas->kartuPerHalaman()),
        );

        $tinggiKertasMm = $kertas->ukuran()[3] / 72 * 25.4;

        return view('cetak.kartu-akun', [
            'lembar' => $lembar,
            'tinggiBaris' => round(($tinggiKertasMm - 2 * self::MARGIN_MM) / $kertas->barisPerHalaman() - 1.5, 1),
        ])->render();
    }

    /**
     * @param  list<KartuAkun>  $kartu
     */
    public function buat(array $kartu, KertasKartuAkun $kertas): string
    {
        return (string) $this->gambar($kartu, $kertas)->output();
    }

    /**
     * Menggambar kartu dan mengembalikan dompdf yang sudah dirender, supaya
     * halamannya bisa dihitung atau PDF-nya diambil lewat buat().
     * $panggilanBalik dipasang ke dompdf (setCallbacks) untuk memeriksa
     * posisi elemen selama penggambaran, karena pohon frame dibuang
     * sesudah render.
     *
     * @param  list<KartuAkun>  $kartu
     * @param  list<array{event: string, f: callable}>  $panggilanBalik
     */
    public function gambar(array $kartu, KertasKartuAkun $kertas, array $panggilanBalik = []): Dompdf
    {
        $folder = storage_path('app/dompdf-font');

        $options = new Options;
        $options->setDefaultFont('Helvetica');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setFontDir($folder);
        $options->setFontCache($folder);

        $dompdf = new Dompdf($options);
        $dompdf->setCallbacks($panggilanBalik);
        $dompdf->setPaper($kertas->ukuran());
        $dompdf->loadHtml($this->html($kartu, $kertas));
        $dompdf->render();

        return $dompdf;
    }

    private function qr(string $alamat): string
    {
        return (string) (new QRCode(new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => true,
            'scale' => 4,
        ])))->render($alamat);
    }
}
