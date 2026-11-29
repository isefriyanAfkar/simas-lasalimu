<?php

namespace App\Domains\Attendance\Enums;

/**
 * How a scan was read: the kind of the recognised card, or tidak_dikenal
 * when no card has the code.
 */
enum MetodeScan: string
{
    case Rfid = 'rfid';
    case Qr = 'qr';
    case TidakDikenal = 'tidak_dikenal';

    public static function dari(JenisKartu $jenis): self
    {
        return match ($jenis) {
            JenisKartu::Rfid => self::Rfid,
            JenisKartu::Qr => self::Qr,
        };
    }
}
