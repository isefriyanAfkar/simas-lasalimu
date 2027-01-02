{{--
    Halaman depan publik: HTML mandiri dengan CSS sebaris, tanpa aset build dan
    tanpa apa pun dari server lain. Semua isian ditampilkan sebagai teks.
    Acuan tampilan: docs/desain/beranda-merah.html.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @unless ($bolehDiindeks)
        <meta name="robots" content="noindex, nofollow">
    @endunless
    <title>{{ $namaSekolah }}</title>
    <meta name="description" content="{{ $deskripsi }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $namaSekolah }}">
    <meta property="og:description" content="{{ $deskripsi }}">
    <meta property="og:url" content="{{ url('/') }}">
    @if ($gambarBagikan)
        <meta property="og:image" content="{{ url($gambarBagikan) }}">
    @endif
    @include('halaman-depan.gaya')
</head>
<body>
    <a class="lompat" href="#isi">Langsung ke isi</a>
    @include('halaman-depan.header')
    <main id="isi">
        @include('halaman-depan.hero')
        @include('halaman-depan.akses-cepat')
        @if ($profil !== null)
            @include('halaman-depan.sambutan')
        @endif
        @if ($pendaftaran !== null)
            @include('halaman-depan.pendaftaran')
        @endif
        @include('halaman-depan.layanan')
    </main>
    @include('halaman-depan.kontak')
</body>
</html>
