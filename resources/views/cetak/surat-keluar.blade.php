{{--
    Templat surat keluar umum (SuratKeluarCetak, dompdf), satu templat untuk
    semua surat keluar. Seluruh teks tetap surat ada di file ini, jadi
    sekolah cukup mengubah file ini untuk mengganti kalimat atau tata
    letaknya. Isi surat adalah teks biasa yang diketik petugas: tidak pernah
    dicetak sebagai HTML. Setiap baris di-escape oleh Blade ({{ }}); baris
    baru dalam satu paragraf menjadi <br />, dan paragraf dipisah baris
    kosong.

    Data dari Service (tidak ada teks surat di PHP):
    $nomor (null sebelum diajukan), $tanggal (teks tanggal Indonesia; null
    sebelum diajukan), $tempat (tempat tanda tangan), $sifat (label),
    $lampiran (teks atau null), $hal, $alamat (daftar baris),
    $paragraf (daftar paragraf, tiap paragraf daftar baris), $kop
    (logo_kiri, logo_kanan, baris, nama_sekolah, keterangan; logo sudah
    berupa data URI atau null), $penandatangan (jabatan, nama, nip), $draf
    (pratinjau bertanda "DRAF — belum disetujui"), dan $qr (data URI gambar
    QR; hanya untuk surat yang sudah disetujui, null untuk pratinjau).

    Kop dan gayanya dipasang dari partial bersama cetak/bagian/kop-surat dan
    cetak/bagian/kop-surat-gaya (sama dengan surat tindak lanjut).

    Penutup (.penutup): paragraf terakhir isi dan blok tanda tangan satu
    pembungkus yang tidak terpotong antar halaman, jadi blok tanda tangan
    dan QR tidak pernah sendirian di halaman baru; paragraf terakhir ikut
    pindah bersamanya.

    Blok tanda tangan (tidak pernah terpotong antar halaman): ruang kosong
    antara jabatan dan nama tetap untuk tanda tangan basah dan stempel; di
    bawah nama ada baris "NIP. ..." ("NIP. -" bila kosong). QR (sekitar 12 mm
    di bawah baris NIP, rata tengah kolomnya, dengan keterangan kecil "Pindai
    untuk memeriksa keaslian dokumen") hanya ada bila $qr terisi, yaitu surat
    yang sudah disetujui. Pratinjau draf tidak memuat QR, bingkai, maupun
    ruangnya. Atribut data-penanda dibaca test.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Surat keluar</title>
<style>
    @page { margin: 15mm 20mm; }
    body { font-family: Helvetica, sans-serif; font-size: 11pt; color: #000; margin: 0; line-height: 1.4; }
    @include('cetak.bagian.kop-surat-gaya')
    p { margin: 0 0 3mm; text-align: justify; }
    p.isi-paragraf { text-indent: 10mm; }
    table.tanggal { width: 100%; border-collapse: collapse; margin: 0 0 4mm; }
    table.tanggal td { text-align: right; padding: 0; }
    table.data { border-collapse: collapse; margin: 0 0 4mm; }
    table.data td { padding: 0.5mm 0; vertical-align: top; }
    table.data td.label { width: 22mm; }
    table.data td.titik { width: 5mm; }
    .tujuan { margin: 0 0 5mm; }
    .penutup { page-break-inside: avoid; }
    table.tanda-tangan { width: 100%; border-collapse: collapse; margin-top: 6mm; page-break-inside: avoid; }
    table.tanda-tangan td { width: 50%; text-align: center; vertical-align: top; padding: 0; }
    .ruang-tanda-tangan { height: 20mm; }
    .nama-penandatangan { font-weight: bold; text-decoration: underline; }
    .blok-qr { margin-top: 12mm; }
    .blok-qr img { display: block; width: 20mm; height: 20mm; margin: 0 auto; }
    .keterangan-qr { font-size: 7pt; margin-top: 1mm; }
    .draf { text-align: center; font-size: 10pt; font-weight: bold; color: #b00000; border: 1pt solid #b00000; margin: 0 0 4mm; padding: 1mm 0; }
</style>
</head>
<body>
@include('cetak.bagian.kop-surat')

@if ($draf)
    <p class="draf" data-penanda="draf">DRAF — belum disetujui</p>
@endif

<table class="tanggal">
    <tr>
        <td>{{ $tempat }}, {{ $tanggal ?? '(tanggal diberikan saat diajukan)' }}</td>
    </tr>
</table>

<table class="data">
    <tr>
        <td class="label">Nomor</td>
        <td class="titik">:</td>
        <td>{{ $nomor ?? '(nomor diberikan saat diajukan)' }}</td>
    </tr>
    <tr>
        <td class="label">Sifat</td>
        <td class="titik">:</td>
        <td>{{ $sifat }}</td>
    </tr>
    <tr>
        <td class="label">Lampiran</td>
        <td class="titik">:</td>
        <td>{{ $lampiran ?? '-' }}</td>
    </tr>
    <tr>
        <td class="label">Hal</td>
        <td class="titik">:</td>
        <td>{{ $hal }}</td>
    </tr>
</table>

<div class="tujuan">
    <div>Kepada Yth.</div>
    <div>@foreach ($alamat as $baris){{ $baris }}@if (! $loop->last)<br />
@endif@endforeach</div>
</div>

@foreach ($paragraf as $baris)
@if ($loop->last)
<div class="penutup">
@endif
<p class="isi-paragraf">@foreach ($baris as $teks){{ $teks }}@if (! $loop->last)<br />
@endif@endforeach</p>
@endforeach
@if (count($paragraf) === 0)
<div class="penutup">
@endif

<table class="tanda-tangan">
    <tr>
        <td></td>
        <td>
            <div>{{ $penandatangan['jabatan'] }}</div>
            <div class="ruang-tanda-tangan"></div>
            <div class="nama-penandatangan">{{ $penandatangan['nama'] }}</div>
            <div>NIP. {{ filled($penandatangan['nip']) ? $penandatangan['nip'] : '-' }}</div>
            @if ($qr !== null)
                <div class="blok-qr">
                    <img src="{{ $qr }}" alt="" data-penanda="qr">
                    <div class="keterangan-qr">Pindai untuk memeriksa keaslian dokumen</div>
                </div>
            @endif
        </td>
    </tr>
</table>
</div>
</body>
</html>
