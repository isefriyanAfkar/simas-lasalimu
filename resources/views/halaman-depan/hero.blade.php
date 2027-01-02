{{--
    Slide dijajarkan dalam satu baris yang bisa digeser (scroll-snap), jadi
    semua isinya terbaca tanpa JavaScript. Hanya gambar slide pertama yang
    dimuat langsung.
--}}
<section class="hero" aria-label="Sorotan sekolah">
    <div class="deretan" @if (count($daftarSlide) > 1) tabindex="0" @endif>
        @foreach ($daftarSlide as $slide)
            <div @class(['slide', 'berfoto' => $slide['foto'] !== null])>
                @if ($slide['foto'] !== null)
                    <img class="gambar" src="{{ $slide['foto']['url'] }}" alt="{{ $slide['foto']['keterangan'] }}" loading="{{ $loop->first ? 'eager' : 'lazy' }}">
                @elseif ($slide['ilustrasi'])
                    @include('halaman-depan.ilustrasi')
                @endif
                <div class="wadah">
                    <div class="teks">
                        @if ($loop->first)
                            <h1>{{ $slide['judul'] }}</h1>
                        @else
                            <h2>{{ $slide['judul'] }}</h2>
                        @endif
                        @if ($slide['teks'] !== null)
                            <p>{{ $slide['teks'] }}</p>
                        @endif
                        @if ($slide['tombol'] !== null)
                            <a class="tombol-slide" href="{{ $slide['tombol']['tautan'] }}">{{ $slide['tombol']['teks'] }}</a>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
</section>
