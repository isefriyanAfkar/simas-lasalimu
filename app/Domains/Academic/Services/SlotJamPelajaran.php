<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\JenisSlotJam;
use Carbon\CarbonImmutable;

/**
 * One slot of a school day as JamPelajaran reads it: the lesson number
 * (jamKe, null for a slot that is not a lesson), the times as "HH:MM" on
 * the school's clock, and the same times as moments in the school's time
 * zone (mulaiPada, selesaiPada).
 */
final readonly class SlotJamPelajaran
{
    public function __construct(
        public ?int $jamKe,
        public string $mulai,
        public string $selesai,
        public JenisSlotJam $jenis,
        public CarbonImmutable $mulaiPada,
        public CarbonImmutable $selesaiPada,
    ) {}
}
