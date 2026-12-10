<?php

namespace App\Domains\Foundation\Services;

/**
 * Kata sandi sementara untuk kartu akun: tiga kata Indonesia pendek huruf
 * kecil dan dua angka 2–9, dipisah tanda hubung (misalnya
 * "kopi-meja-padi-47"), supaya mudah diketik dari kertas. Tanpa huruf besar
 * dan tanpa angka 0 dan 1, sehingga tidak tertukar dengan huruf O dan l.
 * Dipilih dengan random_int dari DAFTAR_KATA (128 kata): 128³ × 64 ≈ 134
 * juta kemungkinan, cukup untuk batas BERLAKU_HARI hari dengan pembatasan
 * percobaan masuk.
 */
final class KataSandiSementara
{
    public const int BERLAKU_HARI = 7;

    /**
     * @var list<string>
     */
    private const array DAFTAR_KATA = [
        'abu', 'adik', 'air', 'akar', 'alam', 'angin', 'anggur', 'apel',
        'awan', 'ayam', 'bambu', 'bantal', 'batu', 'bawang', 'bebek', 'bekal',
        'benih', 'beras', 'bintang', 'buku', 'bulan', 'bunga', 'buah', 'busur',
        'cabai', 'cahaya', 'cangkir', 'cemara', 'cerita', 'daun', 'delima', 'domba',
        'durian', 'elang', 'embun', 'emas', 'gajah', 'garam', 'gelas', 'gitar',
        'gula', 'gunung', 'hujan', 'hutan', 'ikan', 'intan', 'jagung', 'jahe',
        'jalan', 'jambu', 'jendela', 'jeruk', 'kabut', 'kain', 'kakak', 'kancil',
        'kapal', 'kebun', 'kelapa', 'kemiri', 'kenari', 'kerang', 'kijang', 'kopi',
        'kuda', 'kunci', 'laut', 'lampu', 'langit', 'layang', 'lebah', 'lemon',
        'madu', 'mangga', 'manis', 'mawar', 'meja', 'melati', 'merpati', 'mutiara',
        'nanas', 'nasi', 'nelayan', 'nusa', 'ombak', 'padi', 'pagi', 'pantai',
        'papan', 'pasir', 'pena', 'pelangi', 'perahu', 'petani', 'pinus', 'pisang',
        'pohon', 'pulau', 'rakit', 'rambutan', 'rusa', 'sagu', 'salak', 'sapi',
        'sawah', 'semut', 'senja', 'sepeda', 'sirih', 'sore', 'sungai', 'surya',
        'tahu', 'tanah', 'tebu', 'teh', 'telaga', 'tempe', 'tenun', 'tiram',
        'topi', 'udang', 'ular', 'umbi', 'wangi', 'warna', 'wortel', 'zaitun',
    ];

    public static function buat(): string
    {
        $kata = [];

        for ($i = 0; $i < 3; $i++) {
            $kata[] = self::DAFTAR_KATA[random_int(0, count(self::DAFTAR_KATA) - 1)];
        }

        return implode('-', $kata).'-'.random_int(2, 9).random_int(2, 9);
    }
}
