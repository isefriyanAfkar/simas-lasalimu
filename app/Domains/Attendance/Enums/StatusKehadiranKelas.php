<?php

namespace App\Domains\Attendance\Enums;

/**
 * Kehadiran seorang siswa di satu pertemuan. Guru memilih hadir, sakit,
 * izin, dispensasi, atau tidak hadir (pilihanGuru); alpa dan bolos hanya
 * diberikan sistem saat penutupan harian, dari "tidak hadir". Tidak ada
 * status terlambat.
 */
enum StatusKehadiranKelas: string
{
    case Hadir = 'hadir';
    case Sakit = 'sakit';
    case Izin = 'izin';
    case Dispensasi = 'dispensasi';
    case TidakHadir = 'tidak_hadir';
    case Alpa = 'alpa';
    case Bolos = 'bolos';

    public function label(): string
    {
        return match ($this) {
            self::Hadir => 'Hadir',
            self::Sakit => 'Sakit',
            self::Izin => 'Izin',
            self::Dispensasi => 'Dispensasi',
            self::TidakHadir => 'Tidak hadir',
            self::Alpa => 'Alpa',
            self::Bolos => 'Bolos',
        };
    }

    /**
     * Status yang boleh dipilih guru, urut seperti di layar.
     *
     * @return array<string, string>
     */
    public static function pilihanGuru(): array
    {
        $pilihan = [];

        foreach ([self::Hadir, self::Sakit, self::Izin, self::Dispensasi, self::TidakHadir] as $status) {
            $pilihan[$status->value] = $status->label();
        }

        return $pilihan;
    }
}
