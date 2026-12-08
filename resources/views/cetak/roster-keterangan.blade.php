{{--
    Keterangan di bawah tabel roster tegak (cetak.roster). Setiap jenis sel
    dijelaskan dengan isinya, supaya roster tetap terbaca dalam cetak
    hitam-putih; warna hanya tambahan. Variabel dari cetak.roster:
    $adaKelompok, $adaKegiatan, $warnaKelompok, $warnaKegiatan.
--}}
<div class="keterangan" data-penanda="keterangan">
    <b>Keterangan:</b>
    huruf dan angka, misalnya D20 = mapel berkode D (lihat Kode Mapel) diajar guru nomor 20 (lihat Kode Guru).
    @if ($adaKelompok)
        Nama kelompok dan angka dalam kurung, misalnya BIO 1 (25) = kelompok mapel pilihan BIO 1 diajar guru nomor 25; siswa rombel di kolom itu mengikuti kelompoknya.
        MC = siswa rombel itu sedang mengikuti kelompok mapel pilihan.
    @endif
    @if ($adaKegiatan)
        Kotak berkode tanpa nomor guru, misalnya P5 = kegiatan untuk semua rombel dan jam yang dicakup kotak itu.
    @endif
    @if ($isi->keterangan !== [])
        <br>Warna:
        @foreach ($isi->keterangan as $satu)
            <span class="kotak-warna" style="background: {{ $satu['jenis'] === 'kelompok' ? $warnaKelompok[$satu['tingkat'] % 3] : $warnaKegiatan[$satu['tingkat'] % 3] }}"></span>
            {{ $satu['jenis'] === 'kelompok' ? 'kelompok mapel pilihan' : 'kegiatan' }} kelas {{ $isi->tingkat[$satu['tingkat']]['nama'] ?? '' }}&nbsp;&nbsp;
        @endforeach
    @endif
</div>
