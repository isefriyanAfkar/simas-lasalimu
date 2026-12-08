{{--
    Templat cetak roster (PdfRoster, dompdf). Mengubah tampilan cukup di
    file ini. $isi: IsiCetakRoster; $logoKiri dan $logoKanan: data URI atau
    null; $ukuranHuruf: ukuran huruf kisi dalam point, dan $lebarJam: lebar
    kolom jam dalam point, keduanya dihitung PdfRoster. Logo dibatasi
    paling lebar 20 mm dan paling tinggi 18 mm. Setiap hari satu tabel yang
    tidak boleh terpotong (hari utuh dalam satu halaman). Legenda mapel,
    legenda guru, kotak QR, dan tanda tangan berada di satu baris tabel:
    dompdf tidak memotong baris tabel, jadi semuanya selalu pindah halaman
    bersama (jangan dipisah ke tabel lain). Atribut data-penanda dibaca
    PdfRoster untuk mencatat halaman dan ukuran.
--}}
@php
    $jumlahKolom = 1 + array_sum(array_map(fn (array $satu): int => count($satu['kolom']), $isi->kolom));
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>{{ $isi->judul }}</title>
<style>
    @page { margin: 8mm; }
    body { font-family: Helvetica, sans-serif; font-size: 6.5pt; color: #000; margin: 0; }
    .kop { width: 100%; border-collapse: collapse; border-bottom: 1.5pt solid #000; margin-bottom: 2mm; }
    .kop td { text-align: center; vertical-align: middle; padding: 0 0 1.5mm; }
    .kop td.logo { width: 22mm; }
    .kop img { max-width: 20mm; max-height: 18mm; }
    .kop .baris { font-size: 8.5pt; text-transform: uppercase; }
    .kop .nama { font-size: 12pt; font-weight: bold; text-transform: uppercase; }
    .kop .keterangan { font-size: 7pt; }
    .judul { text-align: center; font-size: 9.5pt; font-weight: bold; margin: 0; }
    .subjudul { text-align: center; font-size: 7.5pt; margin: 0.5mm 0 2mm; }
    .hari { width: 100%; border-collapse: collapse; table-layout: fixed; page-break-inside: avoid; margin-bottom: 1.5mm; }
    .hari th, .hari td { border: 0.5pt solid #000; padding: 0.3mm 0.4mm; text-align: center; vertical-align: middle; line-height: 1.1; font-size: {{ $ukuranHuruf }}pt; }
    .hari th { background: #e5e7eb; }
    .hari th.nama-hari { background: #d1d5db; text-align: left; text-transform: uppercase; font-size: {{ $ukuranHuruf + 1 }}pt; padding-left: 1.5mm; }
    .hari td.pemisah { background: #f3f4f6; font-style: italic; text-align: left; padding-left: 1.5mm; }
    .hari td.jam { font-weight: bold; white-space: nowrap; }
    .hari td.mc { background: #ede9fe; }
    .legenda-mapel { width: 100%; border-collapse: collapse; margin-bottom: 1.5mm; font-size: 6pt; }
    .legenda-mapel td { vertical-align: top; padding: 0 1mm 0 0; }
    .akhir { width: 100%; border-collapse: collapse; page-break-inside: avoid; margin-top: 2mm; font-size: 6pt; }
    .akhir td { vertical-align: top; }
    .kotak-qr { width: 22mm; height: 22mm; border: 0.5pt solid #000; }
    .tanda-tangan { width: 60mm; padding-left: 6mm; font-size: 7.5pt; }
    .tanda-mc { background: #ede9fe; border: 0.5pt solid #000; padding: 0 1.5mm; }
</style>
</head>
<body>
<table class="kop">
    <tr>
        <td class="logo">@if ($logoKiri !== null)<img src="{{ $logoKiri }}" alt="" data-penanda="logo-kiri">@endif</td>
        <td>
            @foreach ($isi->kop['baris'] as $baris)
                <div class="baris">{{ $baris }}</div>
            @endforeach
            <div class="nama">{{ $isi->kop['nama_sekolah'] }}</div>
            @if ($isi->kop['keterangan'] !== '')
                <div class="keterangan">{{ $isi->kop['keterangan'] }}</div>
            @endif
        </td>
        <td class="logo">@if ($logoKanan !== null)<img src="{{ $logoKanan }}" alt="" data-penanda="logo-kanan">@endif</td>
    </tr>
</table>
<p class="judul">{{ $isi->judul }}</p>
<p class="subjudul">{{ $isi->subjudul }}</p>

@foreach ($isi->hari as $nomorHari => $hari)
    <table class="hari" data-penanda="hari-{{ $nomorHari }}">
        <colgroup>
            <col style="width: {{ $lebarJam }}pt">
            @for ($kolom = 1; $kolom < $jumlahKolom; $kolom++)
                <col>
            @endfor
        </colgroup>
        <tr data-penanda="hari-{{ $nomorHari }}">
            <th class="nama-hari" colspan="{{ $jumlahKolom }}">{{ $hari['nama'] }}</th>
        </tr>
        <tr data-penanda="hari-{{ $nomorHari }}">
            <th rowspan="2">Jam</th>
            @foreach ($isi->kolom as $tingkat)
                <th colspan="{{ count($tingkat['kolom']) }}">{{ $tingkat['tingkat'] }}</th>
            @endforeach
        </tr>
        <tr data-penanda="hari-{{ $nomorHari }}">
            @foreach ($isi->kolom as $tingkat)
                @foreach ($tingkat['kolom'] as $nama)
                    <th>{{ $nama }}</th>
                @endforeach
            @endforeach
        </tr>
        @foreach ($hari['baris'] as $baris)
            @if ($baris['jenis'] === 'pemisah')
                <tr data-penanda="hari-{{ $nomorHari }}">
                    <td class="pemisah" colspan="{{ $jumlahKolom }}">{{ $baris['teks'] }}</td>
                </tr>
            @else
                <tr data-penanda="hari-{{ $nomorHari }}">
                    <td class="jam">{{ $baris['jam'] }}<br>{{ $baris['waktu'] }}</td>
                    @foreach ($baris['sel'] as $sel)
                        <td @class(['mc' => $sel['mc']])>
                            @if ($sel['mc'])
                                MC
                            @else
                                {!! implode('<br>', array_map('e', $sel['isi'])) !!}
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endif
        @endforeach
    </table>
@endforeach

<table class="akhir">
    <tr>
        <td data-penanda="legenda-akhir">
            <table class="legenda-mapel" data-penanda="legenda-mapel">
                <tr>
                    @foreach (array_chunk($isi->mapel, max(1, (int) ceil(count($isi->mapel) / 5)), true) as $kolomMapel)
                        <td>
                            @foreach ($kolomMapel as $kode => $nama)
                                <b>{{ $kode }}</b> = {{ $nama }}<br>
                            @endforeach
                        </td>
                    @endforeach
                </tr>
            </table>
            <b>Nomor guru:</b><br>
            @foreach ($isi->guru as $kode => $nama)
                <b>{{ $kode }}</b> {{ $nama }}@if (! $loop->last) &nbsp;·&nbsp; @endif
            @endforeach
            <div data-penanda="legenda-akhir" style="margin-top: 1mm;">
                <span class="tanda-mc">MC</span> = moving class: siswa rombel ini sedang di kelompok mapel pilihan (kolom Pilihan).
            </div>
        </td>
        <td style="width: 28mm; padding-left: 4mm;"><div class="kotak-qr"></div></td>
        <td class="tanda-tangan" data-penanda="tanda-tangan">
            {{ $isi->tandaTangan['tempat'] }}, {{ $isi->tandaTangan['tanggal'] }}<br>
            {{ $isi->tandaTangan['jabatan'] }},<br><br><br><br><br>
            <b><u>{{ $isi->tandaTangan['nama'] }}</u></b>
            <div data-penanda="tanda-tangan">@if ($isi->tandaTangan['nip'] !== null)NIP {{ $isi->tandaTangan['nip'] }}@endif</div>
        </td>
    </tr>
</table>
</body>
</html>
