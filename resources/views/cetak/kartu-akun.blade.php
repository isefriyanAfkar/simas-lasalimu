{{--
    Kartu akun cetak (PdfKartuAkun): dua kolom kartu per lembar, garis
    putus-putus sebagai garis potong. $lembar: list lembar, setiap lembar
    list baris, setiap baris berisi 1–2 kartu (KartuAkun beserta gambar QR
    alamat masuknya). $tinggiBaris dalam mm.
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
        table.baris { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td.kartu { width: 50%; height: {{ $tinggiBaris }}mm; border: 0.6pt dashed #888; padding: 4mm; vertical-align: top; }
        td.kosong { width: 50%; }
        .judul { font-size: 8pt; color: #555; text-transform: uppercase; letter-spacing: 0.5pt; }
        .nama { font-size: 11pt; font-weight: bold; margin: 1mm 0 2.5mm; }
        table.isi { border-collapse: collapse; width: 100%; }
        table.isi td { padding: 0.6mm 0; vertical-align: top; }
        td.label { width: 24mm; color: #555; }
        .sandi { font-size: 12pt; font-weight: bold; letter-spacing: 0.5pt; }
        .alamat { font-size: 8pt; word-wrap: break-word; }
        .qr { width: 22mm; height: 22mm; }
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
                            <table class="isi">
                                <tr>
                                    <td>
                                        <table class="isi">
                                            <tr><td class="label">Nama pengguna</td><td><span class="sandi">{{ $isi['kartu']->username }}</span></td></tr>
                                            <tr><td class="label">Kata sandi</td><td><span class="sandi">{{ $isi['kartu']->kataSandi }}</span></td></tr>
                                            <tr><td class="label">Alamat masuk</td><td class="alamat">{{ $isi['kartu']->alamatMasuk }}</td></tr>
                                        </table>
                                    </td>
                                    <td style="width: 24mm; text-align: right;"><img class="qr" src="{{ $isi['qr'] }}" alt=""></td>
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
