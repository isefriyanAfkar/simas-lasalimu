<?php

/**
 * Membuat video palsu berisi satu kode QR untuk kamera palsu Edge/Chromium
 * (--use-file-for-fake-video-capture), dipakai scripts/uji-kamera-kios.ps1.
 *
 * Hanya alat bantu uji di laptop pengembang; tidak dipakai aplikasi. Kode QR
 * dibuat dengan chillerlan/php-qrcode yang sudah terpasang, digambar sebagai
 * kotak hitam pada latar putih 640x480, lalu ditulis sebagai berkas Y4M
 * (YUV4MPEG2, I420) berisi beberapa frame yang sama. Chromium mengulang
 * berkas itu terus-menerus sebagai keluaran kamera.
 *
 * Pemakaian: php scripts/buat-video-qr.php <berkas keluaran .y4m> <teks QR>
 */

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

require __DIR__.'/../vendor/autoload.php';

if ($argc < 3) {
    fwrite(STDERR, "Pemakaian: php scripts/buat-video-qr.php <berkas keluaran .y4m> <teks QR>\n");
    exit(2);
}

[, $keluaran, $teks] = $argv;

const LEBAR = 640;
const TINGGI = 480;
const JUMLAH_FRAME = 5;

$qr = new QRCode(new QROptions([]));
$qr->addByteSegment($teks);
$matriks = $qr->getQRMatrix()->getMatrix(true);
$ukuran = count($matriks);
$skala = intdiv(TINGGI - 40, $ukuran);
$kiri = intdiv(LEBAR - $ukuran * $skala, 2);
$atas = intdiv(TINGGI - $ukuran * $skala, 2);

$bidangY = str_repeat("\xEB", LEBAR * TINGGI);

foreach ($matriks as $baris => $kolom) {
    foreach ($kolom as $lajur => $gelap) {
        if (! $gelap) {
            continue;
        }

        for ($dy = 0; $dy < $skala; $dy++) {
            $awal = ($atas + $baris * $skala + $dy) * LEBAR + $kiri + $lajur * $skala;
            $bidangY = substr_replace($bidangY, str_repeat("\x10", $skala), $awal, $skala);
        }
    }
}

$bidangUV = str_repeat("\x80", intdiv(LEBAR * TINGGI, 4));
$frame = "FRAME\n".$bidangY.$bidangUV.$bidangUV;

$isi = 'YUV4MPEG2 W'.LEBAR.' H'.TINGGI." F30:1 Ip A1:1 C420jpeg\n".str_repeat($frame, JUMLAH_FRAME);

if (file_put_contents($keluaran, $isi) === false) {
    fwrite(STDERR, "Gagal menulis {$keluaran}\n");
    exit(1);
}

echo "Video QR ditulis: {$keluaran} (".strlen($isi)." bita, QR {$ukuran}x{$ukuran} modul, skala {$skala})\n";
