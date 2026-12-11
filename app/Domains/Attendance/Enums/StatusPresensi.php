<?php

namespace App\Domains\Attendance\Enums;

/**
 * A person's attendance on one day. Bolos (left without permission after
 * arriving) is only ever set by a petugas, never automatically.
 */
enum StatusPresensi: string
{
    case Hadir = 'hadir';
    case Izin = 'izin';
    case Sakit = 'sakit';
    case Alpa = 'alpa';
    case Bolos = 'bolos';
    case DinasLuar = 'dinas_luar';
    case Dispensasi = 'dispensasi';

    public function label(): string
    {
        return match ($this) {
            self::Hadir => 'Hadir',
            self::Izin => 'Izin',
            self::Sakit => 'Sakit',
            self::Alpa => 'Alpa',
            self::Bolos => 'Bolos',
            self::DinasLuar => 'Dinas Luar (DL)',
            self::Dispensasi => 'Dispensasi',
        };
    }

    public function warna(): string
    {
        return match ($this) {
            self::Hadir => 'success',
            self::Izin, self::Sakit, self::DinasLuar, self::Dispensasi => 'info',
            self::Alpa, self::Bolos => 'danger',
        };
    }

    /**
     * Satu-satunya aturan "dihitung hadir" untuk semua perhitungan
     * kehadiran gerbang (persen hadir di rekap dan rapor): hadir, serta
     * tugas resmi, yaitu dinas luar (PTK) dan dispensasi (siswa). Tugas
     * resmi bukan ketidakhadiran dan bukan pelanggaran.
     */
    public function dihitungHadir(): bool
    {
        return match ($this) {
            self::Hadir, self::DinasLuar, self::Dispensasi => true,
            self::Izin, self::Sakit, self::Alpa, self::Bolos => false,
        };
    }

    /**
     * Dinas luar hanya untuk PTK dan dispensasi hanya untuk siswa; status
     * lain untuk kedua kelompok.
     */
    public function bolehUntuk(KelompokPresensi $kelompok): bool
    {
        return match ($this) {
            self::DinasLuar => $kelompok === KelompokPresensi::Ptk,
            self::Dispensasi => $kelompok === KelompokPresensi::Siswa,
            self::Hadir, self::Izin, self::Sakit, self::Alpa, self::Bolos => true,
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
