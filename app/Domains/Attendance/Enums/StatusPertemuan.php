<?php

namespace App\Domains\Attendance\Enums;

/**
 * Status jurnal satu pertemuan. Dipilih guru: terlaksana (dengan materi,
 * foto bukti, dan kehadiran) atau tidak terlaksana (dengan alasan, tanpa
 * kehadiran). Diisi sistem: ditukar, untuk jam asli yang diajarkan di jam
 * lain (ditukar_ke_id).
 */
enum StatusPertemuan: string
{
    case Terlaksana = 'terlaksana';
    case TidakTerlaksana = 'tidak_terlaksana';
    case Ditukar = 'ditukar';

    public function label(): string
    {
        return match ($this) {
            self::Terlaksana => 'Terlaksana',
            self::TidakTerlaksana => 'Tidak terlaksana',
            self::Ditukar => 'Ditukar',
        };
    }
}
