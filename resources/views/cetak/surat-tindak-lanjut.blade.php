{{--
    Templat surat tindak lanjut tata tertib (SuratTindakLanjut, dompdf), satu
    templat untuk semua tahap. Seluruh teks surat ada di file ini, jadi
    sekolah cukup mengubah file ini untuk mengganti judul, kalimat, atau
    tata letaknya.

    Judul menurut tahap (di blok PHP tepat di bawah komentar ini):
    - tahap 25: Surat Peringatan;
    - tahap 50, 70, dan 80: Surat Panggilan Orang Tua/Wali;
    - tahap 100: Surat Pemberitahuan.

    Data dari Service (tidak ada teks surat di PHP):
    $tahap (enum TahapPoin), $siswa (nama, nis, rombel), $total (total poin
    pelanggaran saat ini), $nomorSurat, $pertemuan (hari, tanggal, pukul,
    tempat; null kecuali tahap panggilan), $kop (logo_kiri, logo_kanan,
    baris, nama_sekolah, keterangan; logo sudah berupa data URI atau null),
    $penandatangan (tempat, tanggal, bk: nama dan nip, kepala: jabatan,
    nama, dan nip), $draf (pratinjau bertanda "DRAF — belum disetujui"), dan
    $qr (data URI gambar QR; hanya untuk surat yang sudah disetujui, null
    untuk pratinjau).

    Blok tanda tangan: ruang kosong antara jabatan dan nama tetap untuk
    tanda tangan basah dan stempel. Di bawah nama ada baris "NIP. ..."
    ("NIP. -" bila kosong), untuk kepala sekolah dan guru BK. QR (sekitar
    20 mm di bawah baris NIP kepala sekolah, rata tengah kolomnya, dengan
    keterangan kecil "Pindai untuk memeriksa keaslian dokumen") hanya ada
    bila $qr terisi, yaitu surat yang sudah disetujui. Pratinjau draf tidak
    memuat QR, bingkai, maupun ruangnya. Atribut data-penanda dibaca test.

    Surat tidak memuat kode, uraian, atau keterangan pelanggaran, dan tidak
    memuat hasil atau catatan BK: data itu memang tidak dikirim ke sini.
--}}
@php
    $judul = match ($tahap->value) {
        25 => 'Surat Peringatan',
        50, 70, 80 => 'Surat Panggilan Orang Tua/Wali',
        default => 'Surat Pemberitahuan',
    };
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>{{ $judul }}</title>
<style>
    @page { margin: 15mm 20mm; }
    body { font-family: Helvetica, sans-serif; font-size: 11pt; color: #000; margin: 0; line-height: 1.4; }
    .kop { width: 100%; border-collapse: collapse; border-bottom: 2pt solid #000; margin-bottom: 5mm; }
    .kop td { text-align: center; vertical-align: middle; padding: 0 0 2mm; }
    .kop td.logo { width: 24mm; }
    .kop img { max-width: 22mm; max-height: 20mm; }
    .kop .baris { font-size: 10pt; text-transform: uppercase; }
    .kop .nama { font-size: 14pt; font-weight: bold; text-transform: uppercase; }
    .kop .keterangan-kop { font-size: 8.5pt; }
    .judul { text-align: center; font-size: 13pt; font-weight: bold; text-decoration: underline; margin: 0; }
    .nomor { text-align: center; margin: 1mm 0 6mm; }
    p { margin: 0 0 3mm; text-align: justify; }
    table.data { border-collapse: collapse; margin: 0 0 4mm 8mm; }
    table.data td { padding: 0.5mm 0; vertical-align: top; }
    table.data td.label { width: 55mm; }
    table.data td.titik { width: 5mm; }
    table.tanda-tangan { width: 100%; border-collapse: collapse; margin-top: 8mm; page-break-inside: avoid; }
    table.tanda-tangan td { width: 50%; text-align: center; vertical-align: top; padding: 0; }
    .ruang-tanda-tangan { height: 20mm; }
    .nama-penandatangan { font-weight: bold; text-decoration: underline; }
    .blok-qr { margin-top: 20mm; }
    .blok-qr img { display: block; width: 22mm; height: 22mm; margin: 0 auto; }
    .keterangan-qr { font-size: 7pt; margin-top: 1mm; }
    .draf { text-align: center; font-size: 10pt; font-weight: bold; color: #b00000; border: 1pt solid #b00000; margin: 0 0 4mm; padding: 1mm 0; }
</style>
</head>
<body>
<table class="kop">
    <tr>
        <td class="logo">@if ($kop['logo_kiri'] !== null)<img src="{{ $kop['logo_kiri'] }}" alt="">@endif</td>
        <td>
            @foreach ($kop['baris'] as $baris)
                <div class="baris">{{ $baris }}</div>
            @endforeach
            <div class="nama">{{ $kop['nama_sekolah'] }}</div>
            @if ($kop['keterangan'] !== '')
                <div class="keterangan-kop">{{ $kop['keterangan'] }}</div>
            @endif
        </td>
        <td class="logo">@if ($kop['logo_kanan'] !== null)<img src="{{ $kop['logo_kanan'] }}" alt="">@endif</td>
    </tr>
</table>

@if ($draf)
    <p class="draf" data-penanda="draf">DRAF — belum disetujui</p>
@endif

<p class="judul">{{ $judul }}</p>
<p class="nomor">Nomor: {{ $nomorSurat }}</p>

@if ($pertemuan !== null)
    <p>Kepada Yth. Bapak/Ibu orang tua/wali dari siswa berikut:</p>
@else
    <p>Yang bertanda tangan di bawah ini, guru Bimbingan dan Konseling {{ $kop['nama_sekolah'] }}, menyampaikan bahwa siswa berikut:</p>
@endif

<table class="data">
    <tr>
        <td class="label">Nama</td>
        <td class="titik">:</td>
        <td>{{ $siswa['nama'] }}</td>
    </tr>
    <tr>
        <td class="label">NIS</td>
        <td class="titik">:</td>
        <td>{{ $siswa['nis'] }}</td>
    </tr>
    <tr>
        <td class="label">Kelas</td>
        <td class="titik">:</td>
        <td>{{ $siswa['rombel'] }}</td>
    </tr>
    <tr>
        <td class="label">Total poin pelanggaran saat ini</td>
        <td class="titik">:</td>
        <td>{{ $total }} poin</td>
    </tr>
    <tr>
        <td class="label">Tahap tata tertib</td>
        <td class="titik">:</td>
        <td>{{ $tahap->label() }}</td>
    </tr>
</table>

<p>Sesuai tata tertib sekolah, tindak lanjut untuk tahap ini adalah: {{ $tahap->tindakan() }}.</p>

@switch($tahap->value)
    @case(25)
        <p>Surat peringatan ini disampaikan agar siswa yang bersangkutan memperbaiki sikap dan perilakunya, dan agar orang tua/wali ikut membimbing putra/putrinya di rumah.</p>
        @break
    @case(100)
        <p>Surat ini disampaikan sebagai pemberitahuan kepada orang tua/wali bahwa total poin pelanggaran siswa telah mencapai batas akhir yang ditetapkan tata tertib sekolah.</p>
        @break
    @default
        <p>Sehubungan dengan hal tersebut, kami mengharapkan kehadiran Bapak/Ibu orang tua/wali pada pertemuan yang akan dilaksanakan pada:</p>
        <table class="data">
            <tr>
                <td class="label">Hari, tanggal</td>
                <td class="titik">:</td>
                <td>{{ $pertemuan['hari'] }}, {{ $pertemuan['tanggal'] }}</td>
            </tr>
            <tr>
                <td class="label">Pukul</td>
                <td class="titik">:</td>
                <td>{{ $pertemuan['pukul'] }}</td>
            </tr>
            <tr>
                <td class="label">Tempat</td>
                <td class="titik">:</td>
                <td>{{ $pertemuan['tempat'] }}</td>
            </tr>
        </table>
@endswitch

<p>Demikian surat ini disampaikan. Atas perhatian dan kerja sama Bapak/Ibu, kami ucapkan terima kasih.</p>

<table class="tanda-tangan">
    <tr>
        <td>
            <div>Mengetahui,</div>
            <div>{{ $penandatangan['kepala']['jabatan'] }}</div>
            <div class="ruang-tanda-tangan"></div>
            <div class="nama-penandatangan">{{ $penandatangan['kepala']['nama'] }}</div>
            <div>NIP. {{ filled($penandatangan['kepala']['nip']) ? $penandatangan['kepala']['nip'] : '-' }}</div>
            @if ($qr !== null)
                <div class="blok-qr">
                    <img src="{{ $qr }}" alt="" data-penanda="qr">
                    <div class="keterangan-qr">Pindai untuk memeriksa keaslian dokumen</div>
                </div>
            @endif
        </td>
        <td>
            <div>{{ $penandatangan['tempat'] }}, {{ $penandatangan['tanggal'] }}</div>
            <div>Guru Bimbingan dan Konseling</div>
            <div class="ruang-tanda-tangan"></div>
            <div class="nama-penandatangan">{{ $penandatangan['bk']['nama'] }}</div>
            <div>NIP. {{ filled($penandatangan['bk']['nip']) ? $penandatangan['bk']['nip'] : '-' }}</div>
        </td>
    </tr>
</table>
</body>
</html>
