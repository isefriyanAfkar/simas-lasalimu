<?php

namespace App\Domains\Perpustakaan\Enums;

/**
 * Keadaan satu pinjaman: sedang dipinjam, sudah kembali, atau dinyatakan
 * hilang. Baris tidak pernah dihapus.
 */
enum StatusPinjaman: string
{
    case Dipinjam = 'dipinjam';
    case Kembali = 'kembali';
    case Hilang = 'hilang';

    public function label(): string
    {
        return match ($this) {
            self::Dipinjam => 'Dipinjam',
            self::Kembali => 'Kembali',
            self::Hilang => 'Hilang',
        };
    }
}
