{{--
    Kerangka halaman publik buku tamu: HTML mandiri dengan CSS sebaris (tanpa
    aset build, tanpa layout Filament), dirancang untuk layar HP.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('judul', 'Buku Tamu') - {{ $namaSekolah }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif; background: #f3f4f6; color: #111827; line-height: 1.5; }
        main { max-width: 32rem; margin: 0 auto; padding: 0.75rem; }
        .kartu { background: #fff; border-radius: 0.75rem; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.15); padding: 1rem; margin-top: 0.75rem; }
        h1 { font-size: 1.4rem; margin: 0; text-align: center; }
        .sekolah { text-align: center; color: #4b5563; margin: 0.25rem 0 0; overflow-wrap: anywhere; }
        .kolom { margin-bottom: 0.9rem; }
        .kolom > label { display: block; font-weight: 600; margin-bottom: 0.25rem; }
        input[type=text], input[type=tel], input[type=number], textarea { width: 100%; font: inherit; font-size: 1rem; padding: 0.6rem 0.75rem; border: 1px solid #9ca3af; border-radius: 0.5rem; background: #fff; color: #111827; }
        textarea { min-height: 5rem; resize: vertical; }
        .pilihan label { display: flex; gap: 0.6rem; align-items: center; padding: 0.6rem 0.75rem; border: 1px solid #d1d5db; border-radius: 0.5rem; margin-bottom: 0.4rem; font-weight: 400; }
        .pilihan input { width: 1.2rem; height: 1.2rem; flex: none; }
        fieldset { border: 0; padding: 0; margin: 0 0 0.9rem; }
        legend { font-weight: 600; margin-bottom: 0.4rem; padding: 0; }
        .keterangan { font-size: 0.85rem; color: #6b7280; margin: 0.25rem 0 0; }
        .galat { color: #b91c1c; font-size: 0.9rem; margin: 0.25rem 0 0; }
        .galat-umum { background: #fee2e2; color: #991b1b; border-radius: 0.5rem; padding: 0.75rem; margin-bottom: 1rem; }
        button { width: 100%; font: inherit; font-size: 1.1rem; font-weight: 700; padding: 0.85rem; border: 0; border-radius: 0.5rem; background: #2563eb; color: #fff; cursor: pointer; }
        .jebakan { position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden; }
        .pesan-besar { text-align: center; font-size: 1.15rem; }
        a { color: #1d4ed8; }
        [hidden] { display: none !important; }
    </style>
</head>
<body>
    <main>
        <h1>Buku Tamu</h1>
        <p class="sekolah">{{ $namaSekolah }}</p>
        @yield('isi')
    </main>
</body>
</html>
