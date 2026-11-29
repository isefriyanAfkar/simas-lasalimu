<?php

namespace App\Domains\Attendance\Enums;

/**
 * How a card is read: an RFID card on a reader, or a QR code on a scanner.
 * Both readers type the code like a keyboard.
 */
enum JenisKartu: string
{
    case Rfid = 'rfid';
    case Qr = 'qr';

    public function label(): string
    {
        return match ($this) {
            self::Rfid => 'RFID',
            self::Qr => 'QR',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $jenis) {
            $options[$jenis->value] = $jenis->label();
        }

        return $options;
    }
}
