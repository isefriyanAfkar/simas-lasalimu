<?php

namespace App\Domains\Attendance\Enums;

/**
 * Attendance actions recorded explicitly in the activity log (`event`
 * column, log "presensi").
 */
enum AksiPresensi: string
{
    case PengaturanDiubah = 'pengaturan_presensi_diubah';

    public function label(): string
    {
        return match ($this) {
            self::PengaturanDiubah => 'Pengaturan presensi diubah',
        };
    }
}
