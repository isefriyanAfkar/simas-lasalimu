<?php

namespace App\Domains\Academic\Enums;

/**
 * Layanan sebuah mata pelajaran berjenis Layanan: BK atau perpustakaan.
 * Guru yang punya penugasan mapel berlayanan BK di semester aktif adalah
 * guru BK, yang boleh melihat alpa dan bolos presensi kelas semua rombel.
 */
enum LayananMapel: string
{
    case Bk = 'bk';
    case Perpustakaan = 'perpustakaan';

    public function label(): string
    {
        return match ($this) {
            self::Bk => 'BK',
            self::Perpustakaan => 'Perpustakaan',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $layanan) {
            $options[$layanan->value] = $layanan->label();
        }

        return $options;
    }
}
