{{--
    Poster QR buku tamu (CetakBukuTamu, dompdf), satu halaman A4 tegak, untuk
    ditempel di depan sekolah. Data: $kop, $alamat (alamat formulir dari
    APP_URL), $qr (data URI PNG).
--}}
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Poster Buku Tamu</title>
<style>
    @page { margin: 12mm 18mm; }
    body { font-family: Helvetica, sans-serif; color: #000; margin: 0; text-align: center; }
    @include('cetak.bagian.kop-surat-gaya')
    h1 { font-size: 30pt; margin: 8mm 0 2mm; text-transform: uppercase; }
    p.ajakan { font-size: 15pt; margin: 0 0 5mm; }
    img.qr { width: 100mm; height: 100mm; }
    ol { text-align: left; font-size: 14pt; width: 140mm; margin: 6mm auto 0; line-height: 1.5; }
    p.alamat { font-size: 11pt; margin-top: 6mm; word-wrap: break-word; }
</style>
</head>
<body>
@include('cetak.bagian.kop-surat')

<h1>Buku Tamu</h1>
<p class="ajakan">Selamat datang. Mohon isi buku tamu dengan HP Anda.</p>

<img class="qr" src="{{ $qr }}" alt="Kode QR buku tamu">

<ol>
    <li>Buka kamera HP.</li>
    <li>Arahkan ke gambar kotak di atas.</li>
    <li>Ketuk tulisan atau tautan yang muncul.</li>
    <li>Isi lalu tekan tombol <strong>Kirim</strong>.</li>
</ol>

<p class="alamat">Tidak bisa memindai? Ketik di peramban HP: <strong>{{ $alamat }}</strong></p>
</body>
</html>
