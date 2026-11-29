<?php

namespace App\Domains\Attendance\Enums;

/**
 * A person's attendance on one day. Bolos (left without permission after
 * arriving) is only ever set by a petugas, never automatically.
 */
enum StatusPresensi: string
{
    case Hadir = 'hadir';
    case Izin = 'izin';
    case Sakit = 'sakit';
    case Alpa = 'alpa';
    case Bolos = 'bolos';

    public function label(): string
    {
        return match ($this) {
            self::Hadir => 'Hadir',
            self::Izin => 'Izin',
            self::Sakit => 'Sakit',
            self::Alpa => 'Alpa',
            self::Bolos => 'Bolos',
        };
    }

    public function warna(): string
    {
        return match ($this) {
            self::Hadir => 'success',
            self::Izin, self::Sakit => 'info',
            self::Alpa, self::Bolos => 'danger',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }
}
