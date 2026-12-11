{{--
    Penghubung hitung mundur penolakan masuk di halaman login (dipasang
    App\Filament\Pages\Auth\Login::content, lepas dari grid). Server mengisi
    sisa detik dan nama pengguna yang ditolak; logikanya di
    login/skrip.blade.php. Elemen ini tersembunyi (hidden), jadi tidak
    menambah celah di bawah form. wire:key berganti di setiap render, jadi
    setiap jawaban server memulai komponen Alpine baru dari angka server.
--}}
<div hidden>
    @include('filament.pages.auth.login.skrip')

    <div
        wire:key="hitung-mundur-masuk-{{ \Illuminate\Support\Str::random(16) }}"
        x-data="hitungMundurMasuk($el.dataset)"
        data-sisa-detik="{{ $sisaDetik }}"
        data-nama-pengguna="{{ $namaPengguna }}"
    ></div>
</div>
