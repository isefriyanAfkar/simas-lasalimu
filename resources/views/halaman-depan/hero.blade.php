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
    @if (count($daftarSlide) > 1)
        <div class="kendali" hidden>
            <div class="wadah">
                <button type="button" class="bulat" data-arah="-1" aria-label="Slide sebelumnya"><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7"></path></svg></button>
                <button type="button" class="bulat" data-arah="1" aria-label="Slide berikutnya"><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M9 5l7 7-7 7"></path></svg></button>
                <div class="deret-titik">
                    @foreach ($daftarSlide as $slide)
                        <button type="button" class="titik" aria-label="Slide {{ $loop->iteration }}" @if ($loop->first) aria-current="true" @endif><span></span></button>
                    @endforeach
                </div>
                <button type="button" class="jeda">Jeda</button>
            </div>
        </div>
        @include('halaman-depan.skrip-slide')
    @endif
</section>
