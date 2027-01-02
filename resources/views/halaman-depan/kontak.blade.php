{{-- Kaki halaman. Bagian kontak hanya ada bila ada yang diisi. --}}
<footer @class(['kaki', 'ringkas' => $kontak === null]) @if ($kontak !== null) id="kontak" @endif>
    <div class="wadah">
        @if ($kontak !== null)
            <h2 class="judul-bagian">Datang atau hubungi kami</h2>
            @if ($kontak['baris'] !== [])
                <dl>
                    @foreach ($kontak['baris'] as $baris)
                        <div>
                            <dt>{{ $baris['label'] }}</dt>
                            @if ($baris['tautan'])
                                <dd><a href="{{ $baris['tautan'] }}">{{ $baris['teks'] }}</a></dd>
                            @else
                                <dd>{{ $baris['teks'] }}</dd>
                            @endif
                        </div>
                    @endforeach
                </dl>
            @endif
            @if ($kontak['peta'])
                <a class="tombol-peta" href="{{ $kontak['peta'] }}" rel="noopener" target="_blank">Buka di Google Maps</a>
            @endif
        @endif
        <p class="kaki-nama">{{ $namaSekolah }}</p>
    </div>
</footer>
