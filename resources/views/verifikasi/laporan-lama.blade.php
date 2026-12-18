{{--
    Halaman statis tautan lama /verifikasi/laporan/{uuid}. Tidak boleh
    membaca database (termasuk nama sekolah dari pengaturan).
--}}
@extends('verifikasi.kerangka')

@section('judul', 'Verifikasi dokumen')

@section('isi')
    <div class="kartu">
        <p class="keterangan">{{ $teks }}</p>
    </div>
@endsection
