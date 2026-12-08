<?php

namespace App\Domains\Academic\Enums;

/**
 * Kertas cetak roster, selalu mendatar.
 */
enum KertasCetak: string
{
    case F4 = 'f4';
    case A4 = 'a4';

    public function label(): string
    {
        return match ($this) {
            self::F4 => 'F4 mendatar (215 × 330 mm)',
            self::A4 => 'A4 mendatar (210 × 297 mm)',
        };
    }

    /**
     * Ukuran mendatar dalam point untuk dompdf: [0, 0, lebar, tinggi].
     *
     * @return array{0: int, 1: int, 2: float, 3: float}
     */
    public function ukuran(): array
    {
        return match ($this) {
            self::F4 => [0, 0, 935.43, 609.45],
            self::A4 => [0, 0, 841.89, 595.28],
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $kertas) {
            $options[$kertas->value] = $kertas->label();
        }

        return $options;
    }
}
