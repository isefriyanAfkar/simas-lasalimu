<?php

namespace App\Domains\Attendance\Enums;

/**
 * What the school's RFID readers type: the card number in decimal digits,
 * or in hexadecimal. Used to bring a scanned code into one form.
 */
enum FormatRfid: string
{
    case Desimal = 'desimal';
    case Heksadesimal = 'heksadesimal';

    public function label(): string
    {
        return match ($this) {
            self::Desimal => 'Desimal (hanya angka, mis. 0012345678)',
            self::Heksadesimal => 'Heksadesimal (0–9 dan A–F, mis. 00BC614E)',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $format) {
            $options[$format->value] = $format->label();
        }

        return $options;
    }
}
