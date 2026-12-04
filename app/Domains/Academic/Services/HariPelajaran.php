<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Enums\SumberJamPelajaran;

/**
 * The lesson times of one date (JamPelajaran::untuk): where they come from,
 * its name (the holiday, the special period or the pattern), and the slots
 * in order. No slots means no lessons that day.
 */
final readonly class HariPelajaran
{
    /**
     * @param  string  $tanggal  Y-m-d
     * @param  string|null  $nama  the holiday's name for Libur, the period's for PeriodeKhusus, the pattern's for Mingguan
     * @param  list<SlotJamPelajaran>  $slot
     */
    public function __construct(
        public string $tanggal,
        public SumberJamPelajaran $sumber,
        public ?string $nama,
        public array $slot,
    ) {}

    public function adaPelajaran(): bool
    {
        return $this->jumlahJamPelajaran() > 0;
    }

    public function jumlahJamPelajaran(): int
    {
        return count(array_filter($this->slot, fn (SlotJamPelajaran $slot): bool => $slot->jenis === JenisSlotJam::Pelajaran));
    }
}
