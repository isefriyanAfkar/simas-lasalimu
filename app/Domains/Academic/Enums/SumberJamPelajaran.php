<?php

namespace App\Domains\Academic\Enums;

/**
 * Where the lesson times of a date come from (JamPelajaran::untuk), in the
 * order they are read: a holiday (no lessons), a special period, the weekly
 * schedule, or nothing (no lessons).
 */
enum SumberJamPelajaran: string
{
    case Libur = 'libur';
    case PeriodeKhusus = 'periode_khusus';
    case Mingguan = 'mingguan';
    case TanpaPola = 'tanpa_pola';
}
