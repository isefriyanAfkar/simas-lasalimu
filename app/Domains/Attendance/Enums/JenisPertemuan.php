<?php

namespace App\Domains\Attendance\Enums;

/**
 * Jenis jurnal: blok roster (terjadwal), atau mengajar di luar jadwal
 * (tukar) yang menggantikan satu jam asli berstatus ditukar.
 */
enum JenisPertemuan: string
{
    case Terjadwal = 'terjadwal';
    case Tukar = 'tukar';
}
