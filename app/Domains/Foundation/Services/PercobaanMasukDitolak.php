<?php

namespace App\Domains\Foundation\Services;

use Illuminate\Validation\ValidationException;

/**
 * Penolakan oleh PembatasPercobaanMasuk: galat validasi pada kolom nama
 * pengguna ("Terlalu banyak percobaan masuk. Coba lagi dalam N detik."),
 * sama untuk batas nama pengguna dan rem per IP, yang juga membawa sisa
 * detiknya, supaya halaman login bisa menghitung mundur di browser.
 */
class PercobaanMasukDitolak extends ValidationException
{
    public int $sisaDetik = 0;

    public static function selama(int $sisaDetik): self
    {
        $galat = static::withMessages([
            'data.username' => "Terlalu banyak percobaan masuk. Coba lagi dalam {$sisaDetik} detik.",
        ]);
        $galat->sisaDetik = $sisaDetik;

        return $galat;
    }
}
