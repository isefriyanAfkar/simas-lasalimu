{{--
    Isi kolom kanan roster tegak (cetak.roster): kode mapel, kode guru, lalu
    tanda tangan kepala sekolah dengan kotak QR (16 x 16 mm, ukurannya tetap;
    berisi gambar $isi->qr hanya untuk dokumen yang sudah disetujui, selain itu
    kosong). $hanya ('mapel', 'guru',
    atau 'tanda-tangan') dipakai saat roster dipecah per hari, untuk menaruh
    ketiganya berdampingan di bawah tabel.
--}}
@php $hanya ??= null; @endphp
@if ($hanya === null || $hanya === 'mapel')
    <div data-penanda="legenda">
        @foreach ($isi->kodeMapel as $kode => $nama)
            {{ $kode }}. {{ $nama }}<br>
        @endforeach
    </div>
@endif
@if ($hanya === null || $hanya === 'guru')
    <div data-penanda="kode-guru">
        @if ($hanya === null)
            <div class="kepala-kanan">KODE GURU</div>
        @else
            <b>KODE GURU</b><br>
        @endif
        @foreach ($isi->guru as $kode => $nama)
            {{ $kode }}. {{ $nama }}<br>
        @endforeach
    </div>
@endif
@if ($hanya === null || $hanya === 'tanda-tangan')
    <div class="tanda-tangan">
        {{ $isi->tandaTangan['tempat'] }}, {{ $isi->tandaTangan['tanggal'] }}<br>
        {{ $isi->tandaTangan['jabatan'] }}
        <div class="kotak-qr" data-penanda="kotak-qr">@if ($isi->qr !== null)<img src="{{ $isi->qr }}" alt="" data-penanda="qr">@endif</div>
        <b><u>{{ $isi->tandaTangan['nama'] }}</u></b>
        <div data-penanda="tanda-tangan">@if ($isi->tandaTangan['nip'] !== null)NIP {{ $isi->tandaTangan['nip'] }}@endif</div>
    </div>
@endif
