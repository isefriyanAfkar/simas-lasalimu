<?php

namespace App\Domains\Attendance\Enums;

/**
 * Hasil pemeriksaan operator atas satu permohonan. Belum diperiksa tidak
 * menahan berlakunya izin.
 */
enum PemeriksaanPermohonan: string
{
    case BelumDiperiksa = 'belum_diperiksa';
    case Dikonfirmasi = 'dikonfirmasi';
    case Ditolak = 'ditolak';

    public function label(): string
    {
        return match ($this) {
            self::BelumDiperiksa => 'Belum diperiksa',
            self::Dikonfirmasi => 'Dikonfirmasi',
            self::Ditolak => 'Ditolak',
        };
    }
}
