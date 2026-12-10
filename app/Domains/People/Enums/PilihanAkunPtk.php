<?php

namespace App\Domains\People\Enums;

/**
 * Guru dan staf yang diberi kartu akun dalam satu cetak massal. Bawaannya
 * yang belum pernah masuk.
 */
enum PilihanAkunPtk: string
{
    case BelumPernahMasuk = 'belum_pernah_masuk';
    case Semua = 'semua';
    case PerOrang = 'per_orang';

    public function label(): string
    {
        return match ($this) {
            self::BelumPernahMasuk => 'Yang belum pernah masuk',
            self::Semua => 'Semua guru dan staf aktif',
            self::PerOrang => 'Pilih orangnya',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $pilihan) {
            $options[$pilihan->value] = $pilihan->label();
        }

        return $options;
    }
}
