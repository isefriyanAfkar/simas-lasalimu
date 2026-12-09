<?php

namespace App\Domains\Attendance\Enums;

/**
 * Alasan pertemuan tidak terlaksana. Lainnya wajib disertai keterangan.
 */
enum AlasanTidakTerlaksana: string
{
    case Sakit = 'sakit';
    case Dinas = 'dinas';
    case Rapat = 'rapat';
    case KegiatanSekolah = 'kegiatan_sekolah';
    case Lainnya = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::Sakit => 'Guru sakit',
            self::Dinas => 'Tugas dinas',
            self::Rapat => 'Rapat',
            self::KegiatanSekolah => 'Kegiatan sekolah',
            self::Lainnya => 'Lainnya',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $alasan) {
            $options[$alasan->value] = $alasan->label();
        }

        return $options;
    }
}
