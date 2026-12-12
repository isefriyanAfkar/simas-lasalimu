<?php

namespace App\Domains\Kesiswaan\Enums;

/**
 * Bab pelanggaran dalam tata tertib. Nilai case adalah nomor babnya
 * (kategori_poin.bab) dan awalan kode aturan, misalnya "I.A.1".
 */
enum BabPoin: string
{
    case Ketertiban = 'I';
    case Kerajinan = 'II';
    case Kerapian = 'III';

    public function label(): string
    {
        return match ($this) {
            self::Ketertiban => 'Ketertiban',
            self::Kerajinan => 'Kerajinan',
            self::Kerapian => 'Kerapian',
        };
    }
}
