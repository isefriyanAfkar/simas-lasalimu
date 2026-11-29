<?php

namespace App\Domains\Attendance\Enums;

/**
 * Why a card was deactivated. A replaced card keeps the reason it was
 * replaced for; the replacement itself is in the activity log
 * (kartu_diganti).
 */
enum AlasanNonaktifKartu: string
{
    case Hilang = 'hilang';
    case Rusak = 'rusak';
    case Lainnya = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::Hilang => 'Hilang',
            self::Rusak => 'Rusak',
            self::Lainnya => 'Lainnya',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $alasan) {
            $options[$alasan->value] = $alasan->label();
        }

        return $options;
    }
}
