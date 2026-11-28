<?php

namespace App\Domains\Attendance\Services;

/**
 * The four attendance times that hold on one day, as "HH:MM:SS" on the
 * school's clock: arrival opens at mulaiMasuk and is late after batasMasuk;
 * leaving opens at mulaiPulang; the day closes at batasPulang.
 */
final readonly class JamPresensi
{
    public function __construct(
        public string $mulaiMasuk,
        public string $batasMasuk,
        public string $mulaiPulang,
        public string $batasPulang,
    ) {}
}
