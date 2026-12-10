<?php

namespace App\Domains\Attendance\Enums;

/**
 * Alasan pertemuan tidak terlaksana. Lainnya wajib disertai keterangan.
 * Pulang lebih awal hanya diisi sistem (PenutupanJurnalService) untuk
 * blok yang mulai pada atau sesudah jam pulang siswa hari itu, jadi tidak
 * ada di options() yang dipilih guru, piket, atau operator.
 */
enum AlasanTidakTerlaksana: string
{
    case Sakit = 'sakit';
    case Dinas = 'dinas';
    case Rapat = 'rapat';
    case KegiatanSekolah = 'kegiatan_sekolah';
    case Lainnya = 'lainnya';
    case PulangLebihAwal = 'pulang_lebih_awal';

    public function label(): string
    {
        return match ($this) {
            self::Sakit => 'Guru sakit',
            self::Dinas => 'Tugas dinas',
            self::Rapat => 'Rapat',
            self::KegiatanSekolah => 'Kegiatan sekolah',
            self::Lainnya => 'Lainnya',
            self::PulangLebihAwal => 'Pulang lebih awal',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $alasan) {
            if ($alasan === self::PulangLebihAwal) {
                continue;
            }

            $options[$alasan->value] = $alasan->label();
        }

        return $options;
    }
}
