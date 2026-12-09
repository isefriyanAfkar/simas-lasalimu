<?php

namespace App\Domains\Attendance\Enums;

/**
 * Status jurnal satu pertemuan, dipilih guru: terlaksana (dengan materi,
 * foto bukti, dan kehadiran) atau tidak terlaksana (dengan alasan, tanpa
 * kehadiran).
 */
enum StatusPertemuan: string
{
    case Terlaksana = 'terlaksana';
    case TidakTerlaksana = 'tidak_terlaksana';

    public function label(): string
    {
        return match ($this) {
            self::Terlaksana => 'Terlaksana',
            self::TidakTerlaksana => 'Tidak terlaksana',
        };
    }
}
