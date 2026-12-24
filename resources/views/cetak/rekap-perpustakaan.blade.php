{{--
    Templat rekap bulanan Perpustakaan (CetakRekapPerpustakaan, dompdf),
    A4 tegak, untuk kepala sekolah dan dinas. Cetakan sistem biasa: bukan
    dokumen resmi, tanpa QR, tanpa persetujuan. Hanya angka, tanpa nama
    siswa.

    Data dari Service: $rekap (keluaran RekapPerpustakaan::bulan), $periode
    (mis. "November 2026"), $acuan (tanggal acuan keadaan akhir bulan, teks),
    $tempatTanggal, $kop (logo_kiri, logo_kanan, baris, nama_sekolah,
    keterangan; logo sudah berupa data URI atau null), $kepalaSekolah dan
    $petugas (masing-masing nama dan nip, null bila baris dibiarkan kosong
    untuk diisi tangan).

    Kop dan gayanya dipasang dari partial bersama cetak/bagian/kop-surat dan
    cetak/bagian/kop-surat-gaya (sama dengan surat tindak lanjut dan surat
    keluar). Huruf dan jarak dipadatkan supaya data biasa muat satu halaman.
--}}
@php
    $rupiah = fn (int $nominal): string => 'Rp'.number_format($nominal, 0, ',', '.');
    $angka = fn (int $nilai): string => number_format($nilai, 0, ',', '.');
    $koleksi = $rekap['koleksi'];
    $sirkulasi = $rekap['sirkulasi'];
    $belumKembali = $rekap['belum_kembali'];
    $kunjungan = $rekap['kunjungan'];
    $denda = $rekap['denda'];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Rekap Perpustakaan {{ $periode }}</title>
<style>
    @page { margin: 10mm 18mm; }
    body { font-family: Helvetica, sans-serif; font-size: 8.5pt; color: #000; margin: 0; line-height: 1.15; }
    @include('cetak.bagian.kop-surat-gaya')
    .kop { margin-bottom: 3mm; }
    h1 { font-size: 11pt; text-align: center; margin: 0 0 1mm; text-transform: uppercase; }
    p.acuan { text-align: center; margin: 0 0 2mm; font-size: 8pt; }
    h2 { font-size: 9pt; margin: 2.5mm 0 1mm; }
    p.keterangan { font-size: 7.5pt; margin: 0 0 1mm; }
    table.data { width: 100%; border-collapse: collapse; margin: 0 0 1mm; }
    table.data th, table.data td { border: 0.5pt solid #000; padding: 0.4mm 1.5mm; text-align: left; vertical-align: top; }
    table.data th { background: #e8e8e8; font-weight: bold; }
    table.data .angka { text-align: right; }
    table.tanda-tangan { width: 100%; border-collapse: collapse; margin-top: 4mm; page-break-inside: avoid; }
    table.tanda-tangan td { width: 50%; text-align: center; vertical-align: top; padding: 0; }
    .ruang-tanda-tangan { height: 14mm; }
    .nama-penandatangan { font-weight: bold; text-decoration: underline; }
</style>
</head>
<body>
@include('cetak.bagian.kop-surat')

<h1>Rekap Perpustakaan Bulan {{ $periode }}</h1>
<p class="acuan">Hanya angka, tanpa nama siswa. Keadaan akhir bulan dihitung pada {{ $acuan }}{{ $rekap['bulan_berjalan'] ? ' (hari ini, bulan masih berjalan)' : '' }}.</p>

<h2>Koleksi</h2>
<table class="data">
    <thead>
        <tr>
            <th>Jenis buku</th>
            <th class="angka">Judul aktif</th>
            <th class="angka">Eksemplar</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($koleksi['per_jenis'] as $baris)
            <tr>
                <td>{{ $baris['label'] }}</td>
                <td class="angka">{{ $angka($baris['judul']) }}</td>
                <td class="angka">{{ $angka($baris['eksemplar']) }}</td>
            </tr>
        @endforeach
        <tr>
            <th>Jumlah</th>
            <th class="angka">{{ $angka($koleksi['total_judul']) }}</th>
            <th class="angka">{{ $angka($koleksi['total_eksemplar']) }}</th>
        </tr>
    </tbody>
</table>
<p class="keterangan">Judul aktif dan eksemplar adalah keadaan saat ini. Dinyatakan hilang bulan ini: {{ $angka($koleksi['hilang_bulan_ini']) }} eksemplar.</p>

<h2>Sirkulasi bulan ini</h2>
<table class="data">
    <thead>
        <tr>
            <th>Pinjaman menurut tanggal pinjam</th>
            <th class="angka">Eksemplar</th>
        </tr>
    </thead>
    <tbody>
        <tr><td>Perorangan siswa</td><td class="angka">{{ $angka($sirkulasi['perorangan']) }}</td></tr>
        <tr><td>Massal per rombel ({{ $angka($sirkulasi['massal_kelompok']) }} kelompok)</td><td class="angka">{{ $angka($sirkulasi['massal_eksemplar']) }}</td></tr>
        <tr><td>PTK</td><td class="angka">{{ $angka($sirkulasi['ptk']) }}</td></tr>
        <tr><th>Jumlah dipinjam</th><th class="angka">{{ $angka($sirkulasi['total_eksemplar']) }}</th></tr>
        <tr><td>Eksemplar kembali bulan ini (menurut tanggal kembali)</td><td class="angka">{{ $angka($sirkulasi['kembali']) }}</td></tr>
        <tr><td>Siswa peminjam (perorangan dan massal, tiap siswa sekali)</td><td class="angka">{{ $angka($sirkulasi['peminjam_siswa']) }}</td></tr>
        <tr><td>PTK peminjam (tiap PTK sekali)</td><td class="angka">{{ $angka($sirkulasi['peminjam_ptk']) }}</td></tr>
    </tbody>
</table>

<h2>Judul paling sering dipinjam</h2>
<table class="data">
    <thead>
        <tr>
            <th>Judul</th>
            <th class="angka">Eksemplar dipinjam</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($sirkulasi['judul_terbanyak'] as $baris)
            <tr><td>{{ $baris['judul'] }}</td><td class="angka">{{ $angka($baris['jumlah']) }}</td></tr>
        @empty
            <tr><td colspan="2">Belum ada pinjaman pada bulan ini.</td></tr>
        @endforelse
    </tbody>
</table>
<p class="keterangan">Dihitung per eksemplar yang dipinjam bulan ini, termasuk pinjam massal.</p>

<h2>Belum kembali pada {{ $acuan }}</h2>
<table class="data">
    <tbody>
        <tr><td>Eksemplar belum kembali</td><td class="angka">{{ $angka($belumKembali['jumlah']) }}</td></tr>
        <tr><td>Di antaranya lewat jatuh tempo</td><td class="angka">{{ $angka($belumKembali['lewat_jatuh_tempo']) }}</td></tr>
    </tbody>
</table>

<h2>Kunjungan perpustakaan</h2>
<table class="data">
    <tbody>
        <tr><td>Jumlah kunjungan</td><td class="angka">{{ $kunjungan['dicatat'] ? $angka($kunjungan['jumlah']) : 'Belum dicatat' }}</td></tr>
        <tr><td>Orang berbeda (siswa dan guru atau staf, tiap orang sekali)</td><td class="angka">{{ $kunjungan['dicatat'] ? $angka($kunjungan['orang']) : 'Belum dicatat' }}</td></tr>
    </tbody>
</table>

<h2>Denda</h2>
<table class="data">
    <thead>
        <tr>
            <th>Denda</th>
            <th class="angka">Jumlah tagihan</th>
            <th class="angka">Nominal</th>
        </tr>
    </thead>
    <tbody>
        @foreach (\App\Domains\Perpustakaan\Enums\JenisDenda::cases() as $jenis)
            <tr>
                <td>Ditagih bulan ini: {{ $jenis->label() }}</td>
                <td class="angka">{{ $angka($denda['ditagih_per_jenis'][$jenis->value]['jumlah']) }}</td>
                <td class="angka">{{ $rupiah($denda['ditagih_per_jenis'][$jenis->value]['nominal']) }}</td>
            </tr>
        @endforeach
        <tr><th>Ditagih bulan ini (jumlah)</th><th class="angka">{{ $angka($denda['ditagih']['jumlah']) }}</th><th class="angka">{{ $rupiah($denda['ditagih']['nominal']) }}</th></tr>
        <tr><td>Lunas bulan ini</td><td class="angka">{{ $angka($denda['lunas']['jumlah']) }}</td><td class="angka">{{ $rupiah($denda['lunas']['nominal']) }}</td></tr>
        <tr><td>Dibebaskan bulan ini</td><td class="angka">{{ $angka($denda['dibebaskan']['jumlah']) }}</td><td class="angka">{{ $rupiah($denda['dibebaskan']['nominal']) }}</td></tr>
        <tr><td>Belum dibayar pada {{ $acuan }}</td><td class="angka">{{ $angka($denda['belum_dibayar']['jumlah']) }}</td><td class="angka">{{ $rupiah($denda['belum_dibayar']['nominal']) }}</td></tr>
    </tbody>
</table>
<p class="keterangan">Ditagih menurut tanggal tagihan dibuat; lunas dan dibebaskan menurut tanggal diselesaikan; belum dibayar menurut keadaan pada {{ $acuan }}. Tanpa pembukuan kas.</p>

<table class="tanda-tangan">
    <tr>
        <td class="kolom-tanda-tangan">
            <div>Mengetahui,</div>
            <div>Kepala Sekolah</div>
            <div class="ruang-tanda-tangan"></div>
            <div class="nama-penandatangan">{{ $kepalaSekolah['nama'] ?? '........................................' }}</div>
            <div>NIP. {{ $kepalaSekolah['nip'] ?? '..............................' }}</div>
        </td>
        <td class="kolom-tanda-tangan">
            <div>{{ $tempatTanggal }}</div>
            <div>Petugas Perpustakaan</div>
            <div class="ruang-tanda-tangan"></div>
            <div class="nama-penandatangan">{{ $petugas['nama'] ?? '........................................' }}</div>
            <div>NIP. {{ $petugas['nip'] ?? '..............................' }}</div>
        </td>
    </tr>
</table>
</body>
</html>
