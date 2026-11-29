<?php

namespace App\Domains\Attendance\Enums;

/**
 * What PresensiTercatat announces about a daily record.
 */
enum JenisKejadianPresensi: string
{
    case Masuk = 'masuk';
    case Pulang = 'pulang';
    case Alpa = 'alpa';
    case Manual = 'manual';
    case Koreksi = 'koreksi';
}
