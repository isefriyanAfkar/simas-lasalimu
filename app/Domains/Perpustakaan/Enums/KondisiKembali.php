<?php

namespace App\Domains\Perpustakaan\Enums;

/**
 * Kondisi buku saat dikembalikan.
 */
enum KondisiKembali: string
{
    case Baik = 'baik';
    case Rusak = 'rusak';

    public function label(): string
    {
        return match ($this) {
            self::Baik => 'Baik',
            self::Rusak => 'Rusak',
        };
    }
}
