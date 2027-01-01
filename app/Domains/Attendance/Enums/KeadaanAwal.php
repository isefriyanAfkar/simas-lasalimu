<?php

namespace App\Domains\Attendance\Enums;

/**
 * Keadaan presensi gerbang sebelum izin diterapkan pada satu tanggal: belum
 * ada catatan, atau alpa dari penutupan.
 */
enum KeadaanAwal: string
{
    case Kosong = 'kosong';
    case Alpa = 'alpa';
}
