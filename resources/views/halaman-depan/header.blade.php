<header class="kepala">
    <div class="wadah">
        <div class="merek">
            @if ($logo)
                <img src="{{ $logo }}" alt="" width="48" height="48">
            @endif
            <span>{{ $namaSekolah }}</span>
        </div>
        <nav class="menu-lebar" aria-label="Menu utama">
            @foreach ($menu as $teks => $tautan)
                <a href="{{ $tautan }}">{{ $teks }}</a>
            @endforeach
            <a class="tombol-masuk" href="{{ $urlMasuk }}">Masuk SIMAS</a>
        </nav>
        {{-- Menu HP memakai details, sehingga bisa dibuka tanpa JavaScript. --}}
        <details class="menu-hp">
            <summary>Menu</summary>
            <nav aria-label="Menu HP">
                @foreach ($menu as $teks => $tautan)
                    <a href="{{ $tautan }}">{{ $teks }}</a>
                @endforeach
                <a class="tombol-masuk" href="{{ $urlMasuk }}">Masuk SIMAS</a>
            </nav>
        </details>
    </div>
</header>
