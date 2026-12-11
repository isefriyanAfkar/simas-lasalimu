{{--
    Kartu akun cetak (PdfKartuAkun): dua kolom kartu per lembar, garis
    putus-putus sebagai garis potong. $lembar: list lembar, setiap lembar
    list baris, setiap baris berisi 1–2 kartu (KartuAkun beserta gambar QR
    alamat masuknya). $tinggiBaris: tinggi satu baris kartu dalam mm,
    termasuk jarak dalam kartu.

    Tata letak sengaja memakai tabel berukuran tetap (table-layout: fixed,
    lebar kolom dalam mm): dompdf tidak mendukung flex atau float yang
    andal, dan pada tabel berukuran otomatis sebuah alamat tanpa titik patah
    melebarkan sel sehingga kolom QR terdorong keluar dari kotak kartu.
    Kolom QR selalu selebar 22 mm di tepi kanan kartu (QR 20 mm); kolom
    teks 64 mm (label 24 mm, nilai 40 mm); teks yang terlalu
    panjang pindah baris (overflow-wrap: anywhere), tidak melebarkan kartu.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Kartu akun</title>
    <style>
        @page { margin: 8mm; }
        body { font-family: Helvetica, sans-serif; font-size: 9pt; color: #111; margin: 0; }
        .lembar { page-break-after: always; }
        .lembar:last-child { page-break-after: auto; }
        table.baris { width: 100%; border-collapse: collapse; table-layout: fixed; page-break-inside: avoid; }
        table.baris tr { page-break-inside: avoid; }
        td.kartu { width: 50%; height: {{ round($tinggiBaris - 8, 1) }}mm; border: 0.6pt dashed #888; padding: 4mm; vertical-align: top; }
        td.kosong { width: 50%; }
        .judul { font-size: 8pt; color: #555; text-transform: uppercase; letter-spacing: 0.5pt; }
        .nama { font-size: 11pt; font-weight: bold; margin: 1mm 0 2.5mm; overflow-wrap: anywhere; }
        table.rangka { width: 100%; border-collapse: collapse; table-layout: fixed; }
        table.rangka td { padding: 0; vertical-align: top; }
        td.kolom-qr { width: 22mm; text-align: right; }
        table.isi { width: 64mm; border-collapse: collapse; table-layout: fixed; }
        table.isi td { padding: 0.6mm 0; vertical-align: top; font-size: 8.5pt; line-height: 1.25; overflow-wrap: anywhere; }
        td.label { width: 24mm; padding-right: 1.5mm; color: #555; }
        td.nilai { font-weight: bold; }
        td.sandi { font-family: Courier, monospace; font-weight: bold; }
        td.alamat { font-weight: normal; }
        .qr { width: 20mm; height: 20mm; }
        .petunjuk { font-size: 7.5pt; color: #333; margin-top: 2mm; }
    </style>
</head>
<body>
@foreach ($lembar as $barisLembar)
    <div class="lembar" data-lembar>
        @foreach ($barisLembar as $baris)
            <table class="baris">
                <tr>
                    @foreach ($baris as $isi)
                        <td class="kartu">
                            <div class="judul">Kartu akun SIMAS</div>
                            <div class="nama">{{ $isi['kartu']->nama }}</div>
                            <table class="rangka">
                                <tr>
                                    <td>
                                        <table class="isi">
                                            <tr><td class="label">Nama pengguna</td><td class="nilai">{{ $isi['kartu']->username }}</td></tr>
                                            <tr><td class="label">Kata sandi</td><td class="nilai sandi">{{ $isi['kartu']->kataSandi }}</td></tr>
                                            <tr><td class="label">Alamat masuk</td><td class="nilai alamat">{{ $isi['kartu']->alamatMasuk }}</td></tr>
                                        </table>
                                    </td>
                                    <td class="kolom-qr"><img class="qr" src="{{ $isi['qr'] }}" alt=""></td>
                                </tr>
                            </table>
                            <div class="petunjuk">Berlaku sampai {{ $isi['berlaku'] }}. Saat pertama masuk, Anda diminta membuat kata sandi sendiri. Simpan kartu ini sampai itu selesai, lalu musnahkan.</div>
                        </td>
                    @endforeach
                    @if (count($baris) === 1)
                        <td class="kosong"></td>
                    @endif
                </tr>
            </table>
        @endforeach
    </div>
@endforeach
</body>
</html>
