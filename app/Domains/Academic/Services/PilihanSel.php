<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;

/**
 * Satu calon isi sebuah sel roster (RosterService::pilihanSel): penugasan
 * rombel itu atau kelompok mapel pilihan tingkat itu, jamnya di versi itu
 * dibanding JP-nya, dan alasan calon itu tidak bisa dipakai di jam itu.
 * Alasannya pesan yang sama dengan penolakan terbitkan, tanpa awalan hari
 * dan jam ke-. Tanpa alasan berarti tersedia.
 */
final readonly class PilihanSel
{
    /**
     * @param  list<string>  $alasan
     */
    public function __construct(
        public PenugasanMengajar|KelompokMapelPilihan $sumber,
        public string $label,
        public int $terisi,
        public int $jp,
        public array $alasan,
    ) {}

    public function tersedia(): bool
    {
        return $this->alasan === [];
    }
}
