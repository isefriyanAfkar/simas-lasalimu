{{-- Formulir ditutup sementara atau batas kiriman tercapai: hanya pesan sopan. --}}
@extends('tamu.kerangka')

@section('isi')
    <div class="kartu">
        <p class="pesan-besar">{{ $pesan }}</p>
    </div>
@endsection
