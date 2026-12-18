{{--
    Halaman verifikasi publik sebuah kode: $hasil (HasilVerifikasi), $namaSekolah,
    dan $urlBuka (tombol "Buka dokumen" hanya bila pengunjung berhak). Hanya
    kolom aman jenis dokumen yang tampil; tidak ada data pribadi dan tidak ada
    alasan pencabutan.
--}}
@extends('verifikasi.kerangka')

@section('judul', $hasil->status->label())

@section('isi')
    @if (filled($namaSekolah))
        <p class="sekolah">{{ $namaSekolah }}</p>
    @endif

    <div class="kartu">
        <span class="status status-{{ $hasil->status->value }}">{{ $hasil->status->label() }}</span>

        @if (filled($hasil->keterangan))
            <p class="keterangan">{{ $hasil->keterangan }}</p>
        @endif

        @if ($hasil->kolom !== [])
            <dl>
                @foreach ($hasil->kolom as $label => $nilai)
                    <dt>{{ $label }}</dt>
                    <dd>{{ $nilai }}</dd>
                @endforeach
            </dl>
        @endif

        @if ($urlBuka !== null)
            <a class="tombol" href="{{ $urlBuka }}" target="_blank" rel="noopener">Buka dokumen</a>
        @endif
    </div>

    <p class="kecil">Verifikasi dokumen resmi SIMAS</p>
@endsection
