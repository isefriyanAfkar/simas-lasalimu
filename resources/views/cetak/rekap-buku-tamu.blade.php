{{--
    Rekap bulanan buku tamu (CetakBukuTamu, dompdf), A4 tegak. Angka per
    golongan dan daftar tamu tanpa nomor HP dan tanpa saran. Semua isian tamu
    dicetak lewat {{ }} (teks biasa). Data: $rekap (RekapBukuTamu::bulan),
    $periode, $dicetak, $kop, $tidakDimuat (tamu di luar batas daftar).
--}}
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Rekap Buku Tamu {{ $periode }}</title>
<style>
    @page { margin: 10mm 14mm; }
    body { font-family: Helvetica, sans-serif; font-size: 9pt; color: #000; margin: 0; line-height: 1.2; }
    @include('cetak.bagian.kop-surat-gaya')
    h1 { font-size: 11pt; text-align: center; margin: 0 0 1mm; text-transform: uppercase; }
    p.acuan { text-align: center; margin: 0 0 3mm; font-size: 8pt; }
    h2 { font-size: 9.5pt; margin: 4mm 0 1mm; }
    table.data { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.data th, table.data td { border: 0.5pt solid #000; padding: 0.6mm 1.5mm; text-align: left; vertical-align: top; word-wrap: break-word; }
    table.data th { background: #e8e8e8; font-weight: bold; }
    table.data .angka { text-align: right; }
</style>
</head>
<body>
@include('cetak.bagian.kop-surat')

<h1>Rekap Buku Tamu Bulan {{ $periode }}</h1>
<p class="acuan">Isian yang ditandai sampah tidak dihitung. Dicetak {{ $dicetak }}.</p>

<h2>Jumlah per golongan</h2>
<table class="data">
    <thead>
        <tr><th>Golongan</th><th class="angka">Kunjungan</th><th class="angka">Jumlah orang</th></tr>
    </thead>
    <tbody>
        @foreach ($rekap['golongan'] as $baris)
            <tr><td>{{ $baris['label'] }}</td><td class="angka">{{ $baris['kunjungan'] }}</td><td class="angka">{{ $baris['orang'] }}</td></tr>
        @endforeach
        <tr><th>Jumlah</th><th class="angka">{{ $rekap['total']['kunjungan'] }}</th><th class="angka">{{ $rekap['total']['orang'] }}</th></tr>
    </tbody>
</table>

<h2>Daftar tamu</h2>
@if ($tidakDimuat > 0)
    <p>Daftar ini hanya memuat {{ count($rekap['tamu']) }} tamu pertama; {{ $tidakDimuat }} tamu lainnya tidak dimuat. Angka di atas tetap menghitung semuanya. Daftar lengkap ada di menu Daftar Tamu.</p>
@endif
<table class="data">
    <thead>
        <tr>
            <th style="width: 14%">Tanggal</th>
            <th style="width: 18%">Nama</th>
            <th style="width: 22%">Asal</th>
            <th style="width: 28%">Keperluan</th>
            <th style="width: 10%">Golongan</th>
            <th style="width: 8%" class="angka">Orang</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($rekap['tamu'] as $tamu)
            <tr>
                <td>{{ $tamu['tanggal'] }} {{ $tamu['jam'] }}</td>
                <td>{{ $tamu['nama'] }}</td>
                <td>{{ $tamu['asal'] }}</td>
                <td>{{ $tamu['keperluan'] }}</td>
                <td>{{ $tamu['golongan'] }}</td>
                <td class="angka">{{ $tamu['jumlah_orang'] }}</td>
            </tr>
        @empty
            <tr><td colspan="6">Belum ada tamu pada bulan ini.</td></tr>
        @endforelse
    </tbody>
</table>
</body>
</html>
