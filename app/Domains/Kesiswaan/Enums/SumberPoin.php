<?php

namespace App\Domains\Kesiswaan\Enums;

/**
 * Asal sebuah catatan poin: dicatat petugas (manual) atau dibentuk sistem
 * dari presensi (otomatis).
 */
enum SumberPoin: string
{
    case Manual = 'manual';
    case Otomatis = 'otomatis';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::Otomatis => 'Otomatis',
        };
    }
}
