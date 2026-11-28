<?php

namespace App\Domains\Attendance\Enums;

/**
 * Who an attendance rule is for: students, or teachers and staff (PTK).
 * Each group has its own week of times, holidays and time exceptions.
 */
enum KelompokPresensi: string
{
    case Siswa = 'siswa';
    case Ptk = 'ptk';

    public function label(): string
    {
        return match ($this) {
            self::Siswa => 'Siswa',
            self::Ptk => 'Guru dan staf',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $kelompok) {
            $options[$kelompok->value] = $kelompok->label();
        }

        return $options;
    }
}
