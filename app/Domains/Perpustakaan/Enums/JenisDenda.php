<?php

namespace App\Domains\Perpustakaan\Enums;

/**
 * Jenis denda perpustakaan: terlambat (hanya pinjaman perorangan siswa),
 * hilang, dan rusak. Satu tagihan per jenis per pinjaman.
 */
enum JenisDenda: string
{
    case Terlambat = 'terlambat';
    case Hilang = 'hilang';
    case Rusak = 'rusak';

    public function label(): string
    {
        return match ($this) {
            self::Terlambat => 'Terlambat',
            self::Hilang => 'Hilang',
            self::Rusak => 'Rusak',
        };
    }
}
