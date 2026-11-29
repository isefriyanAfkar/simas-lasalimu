<?php

namespace App\Domains\Attendance\Enums;

/**
 * What a scan did: recorded the arrival, recorded the leaving, changed
 * nothing because it was already recorded (ganda), or was refused.
 */
enum HasilScan: string
{
    case Masuk = 'masuk';
    case Pulang = 'pulang';
    case Ganda = 'ganda';
    case Ditolak = 'ditolak';

    public function label(): string
    {
        return match ($this) {
            self::Masuk => 'Masuk',
            self::Pulang => 'Pulang',
            self::Ganda => 'Sudah tercatat',
            self::Ditolak => 'Ditolak',
        };
    }
}
