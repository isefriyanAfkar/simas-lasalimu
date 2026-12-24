<?php

namespace App\Domains\Perpustakaan\Enums;

/**
 * Tujuan kunjungan ke perpustakaan, dipilih petugas sebelum kartu
 * dipindai. Bawaannya membaca buku.
 */
enum TujuanKunjungan: string
{
    case MembacaBuku = 'membaca_buku';
    case PinjamKembali = 'pinjam_kembali';
    case Belajar = 'belajar';
    case Lainnya = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::MembacaBuku => 'Membaca buku',
            self::PinjamKembali => 'Meminjam atau mengembalikan buku',
            self::Belajar => 'Belajar atau mengerjakan tugas',
            self::Lainnya => 'Lainnya',
        };
    }

    public static function bawaan(): self
    {
        return self::MembacaBuku;
    }

    /**
     * @return array<string, string> nilai => label
     */
    public static function pilihan(): array
    {
        $pilihan = [];

        foreach (self::cases() as $tujuan) {
            $pilihan[$tujuan->value] = $tujuan->label();
        }

        return $pilihan;
    }
}
