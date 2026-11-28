<?php

namespace App\Domains\Foundation\Enums;

/**
 * The school's time zone: one of the three Indonesian zones. The value is
 * the PHP time zone name; PengaturanSekolahService makes it the
 * application's time zone, so now(), today() and the scheduler all follow
 * the school's clock.
 */
enum ZonaWaktu: string
{
    case Wib = 'Asia/Jakarta';
    case Wita = 'Asia/Makassar';
    case Wit = 'Asia/Jayapura';

    public function label(): string
    {
        return match ($this) {
            self::Wib => 'WIB (Asia/Jakarta)',
            self::Wita => 'WITA (Asia/Makassar)',
            self::Wit => 'WIT (Asia/Jayapura)',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $zona) {
            $options[$zona->value] = $zona->label();
        }

        return $options;
    }
}
