<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;

/**
 * What holds for one group on one date (JadwalPresensi::untuk): the times,
 * or none when it is not a school day. $libur is the holiday that made it
 * one; $pengecualian the time exception whose times hold.
 */
final readonly class JadwalHarian
{
    public function __construct(
        public string $tanggal,
        public KelompokPresensi $kelompok,
        public ?JamPresensi $jam,
        public ?HariLibur $libur = null,
        public ?PengecualianWaktuPresensi $pengecualian = null,
    ) {}

    public function hariSekolah(): bool
    {
        return $this->jam !== null;
    }
}
