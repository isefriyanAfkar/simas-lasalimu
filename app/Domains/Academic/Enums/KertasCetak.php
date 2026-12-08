<?php

namespace App\Domains\Academic\Enums;

/**
 * Kertas cetak roster. Urutan kasus adalah urutan pilihan dan urutan
 * mencari kertas bawaan yang muat: tegak dulu (seminggu satu lembar
 * seperti roster kertas sekolah), mendatar untuk sekolah dengan banyak
 * rombel.
 */
enum KertasCetak: string
{
    case F4Tegak = 'f4-tegak';
    case A4Tegak = 'a4-tegak';
    case F4Mendatar = 'f4-mendatar';
    case A4Mendatar = 'a4-mendatar';

    /**
     * Nama singkat, misalnya untuk alasan kertas yang tidak muat.
     */
    public function nama(): string
    {
        return match ($this) {
            self::F4Tegak => 'F4 tegak',
            self::A4Tegak => 'A4 tegak',
            self::F4Mendatar => 'F4 mendatar',
            self::A4Mendatar => 'A4 mendatar',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::F4Tegak => 'F4 tegak (215 × 330 mm)',
            self::A4Tegak => 'A4 tegak (210 × 297 mm)',
            self::F4Mendatar => 'F4 mendatar (330 × 215 mm)',
            self::A4Mendatar => 'A4 mendatar (297 × 210 mm)',
        };
    }

    /**
     * Ukuran dalam point untuk dompdf: [0, 0, lebar, tinggi].
     *
     * @return array{0: int, 1: int, 2: float, 3: float}
     */
    public function ukuran(): array
    {
        return match ($this) {
            self::F4Tegak => [0, 0, 609.45, 935.43],
            self::A4Tegak => [0, 0, 595.28, 841.89],
            self::F4Mendatar => [0, 0, 935.43, 609.45],
            self::A4Mendatar => [0, 0, 841.89, 595.28],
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
