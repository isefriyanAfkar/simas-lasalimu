<?php

namespace App\Domains\Attendance\Enums;

/**
 * Attendance actions recorded explicitly in the activity log (`event`
 * column, log "presensi").
 */
enum AksiPresensi: string
{
    case PengaturanDiubah = 'pengaturan_presensi_diubah';
    case KartuDinonaktifkan = 'kartu_dinonaktifkan';
    case KartuDiganti = 'kartu_diganti';
    case HariWajibPtkDiubah = 'hari_wajib_ptk_diubah';

    public function label(): string
    {
        return match ($this) {
            self::PengaturanDiubah => 'Pengaturan presensi diubah',
            self::KartuDinonaktifkan => 'Kartu presensi dinonaktifkan',
            self::KartuDiganti => 'Kartu presensi diganti',
            self::HariWajibPtkDiubah => 'Hari wajib presensi diubah',
        };
    }
}
