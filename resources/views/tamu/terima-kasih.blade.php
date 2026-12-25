{{-- Sesudah kirim: tanpa data tamu mana pun. --}}
@extends('tamu.kerangka')

@section('judul', 'Terima kasih')

@section('isi')
    <div class="kartu">
        <p class="pesan-besar"><strong>Terima kasih.</strong></p>
        <p class="pesan-besar">Kunjungan Anda sudah tercatat. Silakan menuju petugas atau ruang yang Anda tuju.</p>
        <p class="pesan-besar"><a href="{{ route('tamu') }}">Isi untuk tamu lain</a></p>
    </div>
@endsection
