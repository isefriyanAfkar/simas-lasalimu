<?php

namespace App\Domains\BukuTamu\Enums;

/**
 * Golongan tamu untuk rekap. Istilah ini hanya untuk petugas; tamu tidak
 * melihatnya.
 */
enum GolonganTamu: string
{
    case Umum = 'umum';
    case Khusus = 'khusus';

    public function label(): string
    {
        return match ($this) {
            self::Umum => 'Umum',
            self::Khusus => 'Khusus',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function pilihan(): array
    {
        return array_column(array_map(fn (self $golongan): array => [$golongan->value, $golongan->label()], self::cases()), 1, 0);
    }
}
