<?php

namespace App\Domains\Attendance\Events;

use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A daily attendance record was written: an arrival or a leaving from a
 * scan, an absence from the end-of-day closing, a manual entry or a
 * correction. Dispatched only after the transaction commits, and not at
 * all when it is rolled back. No listener yet; a notification module for
 * parents will listen later.
 */
final class PresensiTercatat implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $presensiHarianId,
        public readonly JenisKejadianPresensi $jenis,
    ) {}
}
