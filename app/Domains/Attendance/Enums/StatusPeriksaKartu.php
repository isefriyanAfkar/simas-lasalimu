<?php

namespace App\Domains\Attendance\Enums;

/**
 * Hasil memeriksa sebuah bacaan di layar Periksa Kartu: bacaan yang bukan
 * UID maupun QR sistem, kode yang tidak terdaftar, kartu aktif, atau kartu
 * yang sudah nonaktif.
 */
enum StatusPeriksaKartu: string
{
    case TidakSah = 'tidak_sah';
    case TidakTerdaftar = 'tidak_terdaftar';
    case Aktif = 'aktif';
    case Nonaktif = 'nonaktif';
}
