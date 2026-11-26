<?php

namespace App\Domains\Academic\Enums;

/**
 * The kind of a subject. Pilihan is taught to groups of students who chose
 * it (KelompokMapelPilihan), never per rombel; the others are taught per
 * rombel (PenugasanMengajar). Layanan covers services such as BK and the
 * library.
 */
enum JenisMapel: string
{
    case Umum = 'umum';
    case Pilihan = 'pilihan';
    case MuatanLokal = 'muatan_lokal';
    case Layanan = 'layanan';

    public function label(): string
    {
        return match ($this) {
            self::Umum => 'Umum',
            self::Pilihan => 'Pilihan',
            self::MuatanLokal => 'Muatan lokal',
            self::Layanan => 'Layanan',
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
