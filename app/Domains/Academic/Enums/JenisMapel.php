<?php

namespace App\Domains\Academic\Enums;

/**
 * Jenis mata pelajaran. Pilihan diajarkan kepada kelompok siswa yang
 * memilihnya (KelompokMapelPilihan), tidak pernah per rombel; jenis lain
 * diajarkan per rombel (PenugasanMengajar). Layanan untuk layanan seperti BK
 * dan perpustakaan; Kegiatan untuk kegiatan terjadwal per rombel, misalnya
 * proyek penguatan profil. Selain Pilihan, jenis hanya label tanpa aturan
 * khusus.
 */
enum JenisMapel: string
{
    case Umum = 'umum';
    case Pilihan = 'pilihan';
    case MuatanLokal = 'muatan_lokal';
    case Layanan = 'layanan';
    case Kegiatan = 'kegiatan';

    public function label(): string
    {
        return match ($this) {
            self::Umum => 'Umum',
            self::Pilihan => 'Pilihan',
            self::MuatanLokal => 'Muatan lokal',
            self::Layanan => 'Layanan',
            self::Kegiatan => 'Kegiatan',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $jenis) {
            $options[$jenis->value] = $jenis->label();
        }

        return $options;
    }
}
