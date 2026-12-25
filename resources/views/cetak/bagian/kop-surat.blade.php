{{--
    Markup kop surat (dompdf) bersama untuk surat resmi: tabel dengan logo
    kiri, baris instansi, nama sekolah, keterangan, dan logo kanan. Gayanya
    ada di partial kop-surat-gaya, yang harus ikut dipasang di blok <style>
    templat induk.

    Variabel: $kop dengan kunci logo_kiri dan logo_kanan (data URI atau
    null), baris (daftar teks), nama_sekolah, dan keterangan (teks;
    kosong berarti tidak ditampilkan).

    Dipakai surat tindak lanjut (E-POIN), surat keluar umum, dan cetakan
    sistem (rekap bulanan Perpustakaan, rekap dan poster Buku Tamu; bukan
    dokumen resmi). Cetakan roster punya kop sendiri dan tidak memakai partial
    ini.
--}}
<table class="kop">
    <tr>
        <td class="logo">@if ($kop['logo_kiri'] !== null)<img src="{{ $kop['logo_kiri'] }}" alt="">@endif</td>
        <td>
            @foreach ($kop['baris'] as $baris)
                <div class="baris">{{ $baris }}</div>
            @endforeach
            <div class="nama">{{ $kop['nama_sekolah'] }}</div>
            @if ($kop['keterangan'] !== '')
                <div class="keterangan-kop">{{ $kop['keterangan'] }}</div>
            @endif
        </td>
        <td class="logo">@if ($kop['logo_kanan'] !== null)<img src="{{ $kop['logo_kanan'] }}" alt="">@endif</td>
    </tr>
</table>
