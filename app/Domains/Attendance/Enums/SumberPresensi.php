<?php

namespace App\Domains\Attendance\Enums;

/**
 * Where a daily record's current status came from: a card scan, a manual
 * entry by a petugas, a correction by a petugas, or the end-of-day closing.
 */
enum SumberPresensi: string
{
    case Scan = 'scan';
    case Manual = 'manual';
    case Koreksi = 'koreksi';
    case Otomatis = 'otomatis';

    public function label(): string
    {
        return match ($this) {
            self::Scan => 'Scan',
            self::Manual => 'Manual',
            self::Koreksi => 'Koreksi',
            self::Otomatis => 'Otomatis',
        };
    }
}
