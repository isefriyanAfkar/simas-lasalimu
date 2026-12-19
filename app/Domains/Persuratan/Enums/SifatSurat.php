<?php

namespace App\Domains\Persuratan\Enums;

/**
 * Sifat surat. Surat keluar memakai Biasa, Penting, dan Segera; Rahasia
 * hanya untuk surat masuk.
 */
enum SifatSurat: string
{
    case Biasa = 'biasa';
    case Penting = 'penting';
    case Segera = 'segera';
    case Rahasia = 'rahasia';

    public function label(): string
    {
        return match ($this) {
            self::Biasa => 'Biasa',
            self::Penting => 'Penting',
            self::Segera => 'Segera',
            self::Rahasia => 'Rahasia',
        };
    }

    /**
     * Sifat yang boleh dipilih untuk surat keluar (tanpa Rahasia).
     *
     * @return list<self>
     */
    public static function untukSuratKeluar(): array
    {
        return [self::Biasa, self::Penting, self::Segera];
    }

    /**
     * Pilihan surat keluar: nilai => label.
     *
     * @return array<string, string>
     */
    public static function pilihanSuratKeluar(): array
    {
        $pilihan = [];

        foreach (self::untukSuratKeluar() as $sifat) {
            $pilihan[$sifat->value] = $sifat->label();
        }

        return $pilihan;
    }

    /**
     * Pilihan surat masuk (semua sifat, termasuk Rahasia): nilai => label.
     *
     * @return array<string, string>
     */
    public static function pilihanSuratMasuk(): array
    {
        $pilihan = [];

        foreach (self::cases() as $sifat) {
            $pilihan[$sifat->value] = $sifat->label();
        }

        return $pilihan;
    }
}
