<?php

namespace App\Domains\Attendance\Enums;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A day of the week, numbered as ISO 8601 does: Monday is 1, Sunday is 7.
 */
enum Hari: int
{
    case Senin = 1;
    case Selasa = 2;
    case Rabu = 3;
    case Kamis = 4;
    case Jumat = 5;
    case Sabtu = 6;
    case Minggu = 7;

    public static function dari(CarbonInterface|string $tanggal): self
    {
        $tanggal = is_string($tanggal) ? CarbonImmutable::parse($tanggal) : $tanggal;

        return self::from($tanggal->dayOfWeekIso);
    }

    public function label(): string
    {
        return match ($this) {
            self::Senin => 'Senin',
            self::Selasa => 'Selasa',
            self::Rabu => 'Rabu',
            self::Kamis => 'Kamis',
            self::Jumat => "Jum'at",
            self::Sabtu => 'Sabtu',
            self::Minggu => 'Minggu',
        };
    }
}
