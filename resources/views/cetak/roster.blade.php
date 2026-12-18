{{--
    Templat cetak roster tegak (PdfRoster, dompdf), mengikuti roster kertas
    sekolah. Mengubah tampilan cukup di file ini.

    $isi: IsiCetakRoster; $logoKiri dan $logoKanan: data URI atau null;
    $ukuranHuruf: ukuran huruf tabel (pt); $lebar: lebar kolom hari, jam,
    pukul, kelas, dan kanan (pt), dan judul tingkat yang ditulis dua baris
    (judulDuaBaris, urut tingkat), dihitung PdfRoster; $duaBaris: label
    kelompok dipecah sebelum "(" karena kolomnya sempit; $pecah: seminggu
    tidak muat satu halaman, jadi setiap hari satu tabel dengan judul
    kolomnya sendiri dan legenda serta tanda tangan pindah ke bawah.

    Catatan dompdf: lebar kolom hanya terbaca dengan table-layout auto
    (fixed mengabaikan lebar), dan padding sel ber-rowspan ditambahkan ke
    setiap baris yang dicakupnya, jadi sel ber-rowspan tidak memakai
    padding. Tulisan tegak (rotate) hanya diterapkan saat menggambar; saat
    menyusun, lebarnya tetap lebar tulisan mendatar, jadi lebar div-nya
    dibatasi selebar kolom hari.
    Atribut data-penanda dibaca PdfRoster untuk mencatat halaman dan ukuran.

    Warna dibuat muda supaya teks hitam tetap terbaca setelah difotokopi,
    dan tidak pernah menjadi satu-satunya penanda: setiap jenis sel bisa
    dikenali dari isinya, dijelaskan di keterangan.
--}}
@php
    $warnaKelompok = ['#e6d9f4', '#fde3c3', '#cfe7f7'];
    $warnaKegiatan = ['#dcefd0', '#f8d9ee', '#fff1b8'];
    $jumlahRombel = array_sum(array_map(fn (array $satu): int => count($satu['rombel']), $isi->tingkat));
    $bagian = $pecah ? array_map(fn (int $nomor): array => [$nomor], array_keys($isi->minggu)) : [array_keys($isi->minggu)];
    $label = fn (string $teks): string => $duaBaris ? str_replace(' (', '<br>(', e($teks)) : e($teks);
    $adaKelompok = in_array('kelompok', array_column($isi->keterangan, 'jenis'), true);
    $adaKegiatan = in_array('kegiatan', array_column($isi->keterangan, 'jenis'), true);
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>{{ $isi->judul }}</title>
<style>
    @page { margin: 7mm; }
    body { font-family: Helvetica, sans-serif; font-size: {{ $ukuranHuruf }}pt; color: #000; margin: 0; }
    .kop { width: 100%; border-collapse: collapse; border-bottom: 1.5pt solid #000; margin-bottom: 1.5mm; }
    .kop td { text-align: center; vertical-align: middle; padding: 0 0 1mm; }
    .kop td.logo { width: 22mm; }
    .kop img { max-width: 20mm; max-height: 18mm; }
    .kop .baris { font-size: 8.5pt; text-transform: uppercase; }
    .kop .nama { font-size: 12pt; font-weight: bold; text-transform: uppercase; }
    .kop .keterangan-kop { font-size: 7pt; }
    .judul { text-align: center; font-size: 9.5pt; font-weight: bold; margin: 0; }
    .subjudul { text-align: center; font-size: 7.5pt; margin: 0.5mm 0 1.5mm; }
    table.roster { width: 100%; border-collapse: collapse; margin-bottom: 1.5mm; }
    table.roster.hari-sendiri { page-break-inside: avoid; }
    table.roster th, table.roster td { border: 0.5pt solid #000; padding: 0.15mm 0.3mm; text-align: center; vertical-align: middle; line-height: 1.05; white-space: nowrap; }
    table.roster th { font-weight: bold; }
    table.roster td.hari, table.roster th.hari { padding: 0; font-weight: bold; }
    .tegak { transform: rotate(-90deg); width: {{ $lebar['hari'] }}pt; }
    table.roster td.pemisah { letter-spacing: 0.3pt; text-transform: uppercase; }
    table.roster td.kegiatan { padding: 0; font-weight: bold; font-size: {{ $ukuranHuruf + 1 }}pt; }
    table.roster td.kanan { padding: 0; vertical-align: top; text-align: left; white-space: normal; }
    .isi-kanan { padding: 0.6mm 0.8mm; }
    .kepala-kanan { font-weight: bold; text-align: center; border-top: 0.5pt solid #000; border-bottom: 0.5pt solid #000; margin: 1mm -0.8mm 0.6mm; padding: 0.3mm 0; }
    .tanda-tangan { text-align: center; margin-top: 2mm; }
    .kotak-qr { width: 16mm; height: 16mm; border: 0.5pt solid #000; margin: 1mm auto; }
    .kotak-qr img { display: block; width: 15mm; height: 15mm; margin: 0.5mm auto; }
    .draf { text-align: center; font-size: 9pt; font-weight: bold; color: #b00000; border: 1pt solid #b00000; margin: 0 0 1.5mm; padding: 0.3mm 0; }
    .akhir { width: 100%; border-collapse: collapse; page-break-inside: avoid; }
    .akhir td { vertical-align: top; padding: 0 2mm 0 0; }
    .keterangan { margin-top: 1mm; line-height: 1.25; }
    .kotak-warna { display: inline-block; width: 6mm; height: 2.4mm; border: 0.5pt solid #000; vertical-align: middle; }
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
                <div class="keterangan-kop">{{ $isi->kop['keterangan'] }}</div>
            @endif
        </td>
        <td class="logo">@if ($logoKanan !== null)<img src="{{ $logoKanan }}" alt="" data-penanda="logo-kanan">@endif</td>
    </tr>
</table>
<p class="judul">{{ $isi->judul }}</p>
<p class="subjudul">{{ $isi->subjudul }}</p>
@if ($isi->draf)
    <p class="draf" data-penanda="draf">DRAF — belum disetujui</p>
@endif

@foreach ($bagian as $nomorHari)
    @php
        $jumlahBaris = array_sum(array_map(fn (int $nomor): int => count($isi->minggu[$nomor]['baris']), $nomorHari));
        $kolomKanan = ! $pecah;
    @endphp
    <table @class(['roster', 'hari-sendiri' => $pecah])>
        <thead>
            <tr data-penanda="judul-kolom">
                <th class="hari" rowspan="2" style="width: {{ $lebar['hari'] }}pt"><div class="tegak">Hari</div></th>
                <th rowspan="2" style="width: {{ $lebar['jam'] }}pt">Jam</th>
                <th rowspan="2" style="width: {{ $lebar['pukul'] }}pt">Pukul</th>
                @foreach ($isi->tingkat as $urutanTingkat => $tingkat)
                    <th colspan="{{ count($tingkat['rombel']) }}">{!! ($lebar['judulDuaBaris'][$urutanTingkat] ?? false) ? 'KELAS<br>' : 'KELAS ' !!}{{ $tingkat['nama'] }}</th>
                @endforeach
                @if ($kolomKanan)
                    <th rowspan="2" style="width: {{ $lebar['kanan'] }}pt">KODE MAPEL</th>
                @endif
            </tr>
            <tr>
                @foreach ($isi->tingkat as $tingkat)
                    @foreach ($tingkat['rombel'] as $rombel)
                        <th style="width: {{ $lebar['kelas'] }}pt">{{ $rombel }}</th>
                    @endforeach
                @endforeach
            </tr>
        </thead>
        <tbody>
            @php $barisPertama = true; @endphp
            @foreach ($nomorHari as $nomor)
                @php $hari = $isi->minggu[$nomor]; @endphp
                @foreach ($hari['baris'] as $urutan => $baris)
                    <tr data-penanda="hari-{{ $nomor }}">
                        @if ($urutan === 0)
                            <td class="hari" rowspan="{{ count($hari['baris']) }}"><div class="tegak">{{ mb_strtoupper($hari['nama']) }}</div></td>
                        @endif
                        @if ($baris['jenis'] === 'pemisah')
                            <td></td>
                            <td>{{ $baris['pukul'] }}</td>
                            <td class="pemisah" colspan="{{ $jumlahRombel }}">{{ $baris['label'] }}</td>
                        @else
                            <td>{{ $baris['jam'] }}</td>
                            <td>{{ $baris['pukul'] }}</td>
                            @foreach ($baris['sel'] as $sel)
                                @if ($sel['kegiatan'] !== null && $sel['pelajaran'] === [] && $sel['kelompok'] === [])
                                    <td class="kegiatan" colspan="{{ $sel['lebar'] }}" rowspan="{{ $sel['tinggi'] }}" style="background: {{ $warnaKegiatan[$sel['tingkat'] % 3] }}">{{ $sel['kegiatan'] }}</td>
                                @else
                                    <td @if ($sel['mc'] || $sel['kelompok'] !== []) style="background: {{ $warnaKelompok[$sel['tingkat'] % 3] }}" @endif>
                                        {!! implode('<br>', [
                                            ...($sel['kegiatan'] !== null ? [e($sel['kegiatan'])] : []),
                                            ...array_map('e', $sel['pelajaran']),
                                            ...array_map($label, $sel['kelompok']),
                                            ...($sel['mc'] && $sel['pelajaran'] === [] && $sel['kelompok'] === [] ? ['MC'] : []),
                                        ]) !!}
                                    </td>
                                @endif
                            @endforeach
                        @endif
                        @if ($kolomKanan && $barisPertama)
                            @php $barisPertama = false; @endphp
                            <td class="kanan" rowspan="{{ $jumlahBaris }}">
                                <div class="isi-kanan">@include('cetak.roster-legenda')</div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
@endforeach

@if ($pecah)
    <div class="akhir">
        <table class="akhir">
            <tr>
                <td style="width: 34%"><b>KODE MAPEL</b><br>@include('cetak.roster-legenda', ['hanya' => 'mapel'])</td>
                <td style="width: 34%">@include('cetak.roster-legenda', ['hanya' => 'guru'])</td>
                <td>@include('cetak.roster-legenda', ['hanya' => 'tanda-tangan'])</td>
            </tr>
        </table>
        @include('cetak.roster-keterangan')
    </div>
@else
    @include('cetak.roster-keterangan')
@endif
</body>
</html>
