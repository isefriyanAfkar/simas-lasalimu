<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\MetodeScan;
use App\Domains\Attendance\Models\KartuPresensi;

/**
 * The result of PengenalKartu::kenali: the card (null when no card has the
 * code), the code in its normal form (null when the reading is no code at
 * all), and how it was read.
 */
final readonly class KartuDikenali
{
    public function __construct(
        public ?KartuPresensi $kartu,
        public ?string $kodeNormal,
        public MetodeScan $metode,
    ) {}
}
