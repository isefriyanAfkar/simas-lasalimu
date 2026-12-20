<?php

namespace App\Domains\Perpustakaan\Enums;

/**
 * Keadaan satu tagihan denda. Tagihan baru selalu BelumDibayar; Lunas dan
 * Dibebaskan (alasan wajib) baru ditulis oleh langkah berikutnya.
 */
enum StatusDenda: string
{
    case BelumDibayar = 'belum_dibayar';
    case Lunas = 'lunas';
    case Dibebaskan = 'dibebaskan';

    public function label(): string
    {
        return match ($this) {
            self::BelumDibayar => 'Belum dibayar',
            self::Lunas => 'Lunas',
            self::Dibebaskan => 'Dibebaskan',
        };
    }
}
