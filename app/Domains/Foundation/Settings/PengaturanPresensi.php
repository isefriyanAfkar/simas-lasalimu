<?php

namespace App\Domains\Foundation\Settings;

use App\Domains\Attendance\Enums\FormatRfid;
use Spatie\LaravelSettings\Settings;

/**
 * Attendance settings. Written only through
 * App\Domains\Attendance\Services\PengaturanPresensiService.
 *
 * - mulai_berlaku: the first date (Y-m-d) attendance counts. Closing a day
 *   (absences for those who did not come) never goes before it; null means
 *   attendance has not started.
 * - format_rfid: what the school's RFID readers type, used to bring a
 *   scanned card number into one form.
 *
 * A property docblock would stop spatie/laravel-settings from casting by the
 * property type (it reads only the docblock's @var), so notes go here.
 */
class PengaturanPresensi extends Settings
{
    public ?string $mulai_berlaku;

    public FormatRfid $format_rfid;

    public static function group(): string
    {
        return 'presensi';
    }
}
