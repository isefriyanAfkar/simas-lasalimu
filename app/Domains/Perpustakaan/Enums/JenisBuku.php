<?php

namespace App\Domains\Perpustakaan\Enums;

/**
 * Golongan buku di daftar: paket siswa (pinjam massal untuk jam pelajaran),
 * buku guru (pegangan setahun), umum, fiksi, dan referensi.
 */
enum JenisBuku: string
{
    case PaketSiswa = 'paket_siswa';
    case BukuGuru = 'buku_guru';
    case Umum = 'umum';
    case Fiksi = 'fiksi';
    case Referensi = 'referensi';

    public function label(): string
    {
        return match ($this) {
            self::PaketSiswa => 'Paket siswa',
            self::BukuGuru => 'Buku guru',
            self::Umum => 'Umum',
            self::Fiksi => 'Fiksi',
            self::Referensi => 'Referensi',
        };
    }

    /**
     * @return array<string, string> nilai => label
     */
    public static function opsi(): array
    {
        $opsi = [];

        foreach (self::cases() as $jenis) {
            $opsi[$jenis->value] = $jenis->label();
        }

        return $opsi;
    }
}
