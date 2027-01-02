<section @class(['profil', 'wadah']) id="profil">
    @if ($profil['teks'] !== null)
        <div class="potret">
            @if ($profil['foto'] !== null)
                <img src="{{ $profil['foto'] }}" alt="Foto {{ $profil['namaKepalaSekolah'] }}, Kepala {{ $namaSekolah }}" loading="lazy">
            @else
                <div class="panel" aria-hidden="true">{{ $namaSekolah }}</div>
            @endif
        </div>
    @endif
    <div class="uraian">
        @if ($profil['teks'] !== null)
            <h2 class="judul-bagian">Sambutan kepala sekolah</h2>
            <p class="sambutan">{{ $profil['teks'] }}</p>
            <p class="nama">{{ $profil['namaKepalaSekolah'] }}</p>
            <p class="jabatan">Kepala {{ $namaSekolah }}</p>
        @else
            <h2 class="judul-bagian">Sekolah dalam angka</h2>
        @endif
        @if ($profil['angka'] !== [])
            <dl class="angka">
                @foreach ($profil['angka'] as $label => $jumlah)
                    <div>
                        <dt>{{ mb_strtolower($label) }}</dt>
                        <dd>{{ number_format($jumlah, 0, ',', '.') }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </div>
</section>
