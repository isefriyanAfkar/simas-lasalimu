<?php

namespace App\Domains\Foundation\Services;

use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Gambar QR sebuah alamat, dipakai dokumen resmi (roster, surat) sesudah
 * disetujui. Hasilnya data URI PNG ("data:image/png;base64,..."), siap
 * untuk atribut src gambar di templat cetak; dibuat dengan chillerlan,
 * seperti kartu akun (PdfKartuAkun).
 */
class GambarQr
{
    public function png(string $alamat): string
    {
        return (string) (new QRCode(new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => true,
            'scale' => 4,
        ])))->render($alamat);
    }
}
