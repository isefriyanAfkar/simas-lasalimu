<?php

namespace App\Domains\Academic\Services;

/**
 * Satu baris panel "Belum terjadwal" (RosterService::belumTerjadwal):
 * penugasan atau kelompok yang jamnya di sebuah versi roster masih kurang
 * dari JP-nya. $kelompok adalah nama rombel ("X-A") atau "Pilihan X" untuk
 * kelompok mapel pilihan tingkat itu.
 */
final readonly class KekuranganJam
{
    public function __construct(
        public string $kelompok,
        public string $label,
        public int $terisi,
        public int $jp,
    ) {}

    /**
     * "X-A Matematika (Hafida) 3 dari 4 jam".
     */
    public function teks(): string
    {
        return "{$this->label} {$this->terisi} dari {$this->jp} jam";
    }
}
