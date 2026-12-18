{{--
    Kerangka halaman verifikasi publik: HTML mandiri dengan CSS sebaris
    (tanpa aset build, tanpa layout Filament, tanpa query database), nyaman
    di layar HP. Dipakai verifikasi.dokumen dan verifikasi.laporan-lama.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('judul', 'Verifikasi dokumen') - SIMAS</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif; background: #f3f4f6; color: #111827; line-height: 1.5; }
        main { max-width: 32rem; margin: 0 auto; padding: 1rem; }
        .kartu { background: #fff; border-radius: 0.75rem; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.15); padding: 1.25rem; margin-top: 1rem; }
        .sekolah { text-align: center; font-size: 0.9rem; color: #4b5563; margin: 0.5rem 0 0; }
        .status { display: block; text-align: center; font-size: 1.5rem; font-weight: 700; padding: 0.75rem; border-radius: 0.5rem; margin: 0 0 1rem; }
        .status-sah { background: #dcfce7; color: #166534; }
        .status-dicabut { background: #fee2e2; color: #991b1b; }
        .status-tidak-ditemukan { background: #fef3c7; color: #92400e; }
        .keterangan { margin: 0 0 1rem; text-align: center; }
        dl { margin: 0; }
        dt { font-size: 0.8rem; color: #6b7280; margin-top: 0.75rem; }
        dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
        .tombol { display: block; text-align: center; margin-top: 1.25rem; padding: 0.75rem; border-radius: 0.5rem; background: #1d4ed8; color: #fff; text-decoration: none; font-weight: 600; }
        .kecil { font-size: 0.8rem; color: #6b7280; text-align: center; margin-top: 1rem; }
    </style>
</head>
<body>
<main>
    @yield('isi')
</main>
</body>
</html>
