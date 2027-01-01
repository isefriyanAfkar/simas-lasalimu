<?php

namespace App\Domains\Attendance\Enums;

/**
 * Jenis permohonan tidak hadir. Nilainya sama dengan status presensi yang
 * ditulis ke gerbang.
 */
enum JenisPermohonan: string
{
    case Izin = 'izin';
    case Sakit = 'sakit';

    public function label(): string
    {
        return match ($this) {
            self::Izin => 'Izin',
            self::Sakit => 'Sakit',
        };
    }

    public function statusPresensi(): StatusPresensi
    {
        return StatusPresensi::from($this->value);
    }
}
