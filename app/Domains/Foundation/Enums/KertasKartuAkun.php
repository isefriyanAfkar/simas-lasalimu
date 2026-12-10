<?php

namespace App\Domains\Foundation\Enums;

/**
 * Kertas cetak kartu akun, tegak, dua kolom kartu per lembar.
 */
enum KertasKartuAkun: string
{
    case A4 = 'a4';
    case F4 = 'f4';

    public function label(): string
    {
        return match ($this) {
            self::A4 => 'A4 (210 × 297 mm), 8 kartu per lembar',
            self::F4 => 'F4 (215 × 330 mm), 10 kartu per lembar',
        };
    }

    /**
     * Ukuran kertas untuk dompdf, dalam point.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    public function ukuran(): array
    {
        return match ($this) {
            self::A4 => [0.0, 0.0, 595.28, 841.89],
            self::F4 => [0.0, 0.0, 609.45, 935.43],
        };
    }

    /**
     * Baris kartu per lembar; setiap baris dua kartu.
     */
    public function barisPerHalaman(): int
    {
        return match ($this) {
            self::A4 => 4,
            self::F4 => 5,
        };
    }

    public function kartuPerHalaman(): int
    {
        return $this->barisPerHalaman() * 2;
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
