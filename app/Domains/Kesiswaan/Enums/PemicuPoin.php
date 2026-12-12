<?php

namespace App\Domains\Kesiswaan\Enums;

/**
 * Kejadian presensi yang mencatat poin pelanggaran secara otomatis. Setiap
 * pemicu terikat pada satu aturan poin (aturan_poin.pemicu_otomatis).
 */
enum PemicuPoin: string
{
    case Alpa = 'alpa';
    case Terlambat = 'terlambat';
    case Bolos = 'bolos';

    public function label(): string
    {
        return match ($this) {
            self::Alpa => 'Alpa',
            self::Terlambat => 'Terlambat',
            self::Bolos => 'Bolos',
        };
    }
}
