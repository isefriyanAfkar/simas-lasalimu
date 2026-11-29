<?php

namespace App\Domains\Attendance\Services;

use RuntimeException;

/**
 * A broken attendance rule that does not come from a form field; the screen
 * shows the message as a notification.
 */
class PelanggaranAturanPresensi extends RuntimeException
{
    public static function kartuSudahNonaktif(): self
    {
        return new self('Kartu ini sudah nonaktif.');
    }
}
