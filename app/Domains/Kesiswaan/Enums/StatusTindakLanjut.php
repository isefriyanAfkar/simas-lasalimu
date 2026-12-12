<?php

namespace App\Domains\Kesiswaan\Enums;

/**
 * Status tindak lanjut sebuah tahap: menunggu BK menanganinya, selesai
 * ditangani, atau gugur (misalnya karena catatan pemicunya dibatalkan
 * sehingga total turun di bawah ambang).
 */
enum StatusTindakLanjut: string
{
    case Menunggu = 'menunggu';
    case Selesai = 'selesai';
    case Gugur = 'gugur';

    public function label(): string
    {
        return match ($this) {
            self::Menunggu => 'Menunggu',
            self::Selesai => 'Selesai',
            self::Gugur => 'Gugur',
        };
    }
}
