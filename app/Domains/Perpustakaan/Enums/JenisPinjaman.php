<?php

namespace App\Domains\Perpustakaan\Enums;

/**
 * Asal pinjaman: perorangan siswa (jatuh tempo paling lama batas di
 * pengaturan), massal per rombel, atau PTK (bawaan akhir semester Genap).
 */
enum JenisPinjaman: string
{
    case SiswaPerorangan = 'siswa_perorangan';
    case SiswaMassal = 'siswa_massal';
    case Ptk = 'ptk';

    public function label(): string
    {
        return match ($this) {
            self::SiswaPerorangan => 'Perorangan siswa',
            self::SiswaMassal => 'Massal per rombel',
            self::Ptk => 'PTK',
        };
    }
}
