<?php

namespace App\Domains\Attendance\Enums;

/**
 * Status jurnal satu pertemuan. Dipilih guru: terlaksana (dengan materi,
 * foto bukti, dan kehadiran) atau tidak terlaksana (dengan alasan, tanpa
 * kehadiran). Diisi sistem: ditukar, untuk jam asli yang diajarkan di jam
 * lain (ditukar_ke_id); tidak terisi, untuk blok terjadwal yang sampai
 * tanggalnya ditutup tidak punya jurnal (PenutupanJurnalService), yang
 * alasannya diisi piket atau operator.
 */
enum StatusPertemuan: string
{
    case Terlaksana = 'terlaksana';
    case TidakTerlaksana = 'tidak_terlaksana';
    case Ditukar = 'ditukar';
    case TidakTerisi = 'tidak_terisi';

    public function label(): string
    {
        return match ($this) {
            self::Terlaksana => 'Terlaksana',
            self::TidakTerlaksana => 'Tidak terlaksana',
            self::Ditukar => 'Ditukar',
            self::TidakTerisi => 'Tidak terisi',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }
}
