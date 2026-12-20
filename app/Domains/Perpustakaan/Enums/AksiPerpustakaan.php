<?php

namespace App\Domains\Perpustakaan\Enums;

/**
 * Aksi Perpustakaan yang dicatat eksplisit di log aktivitas (kolom `event`,
 * log "perpustakaan").
 */
enum AksiPerpustakaan: string
{
    case PengaturanDiubah = 'pengaturan_perpustakaan_diubah';

    public function label(): string
    {
        return match ($this) {
            self::PengaturanDiubah => 'Pengaturan perpustakaan diubah',
        };
    }
}
