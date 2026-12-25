<?php

namespace App\Domains\BukuTamu\Enums;

/**
 * Pilihan "Saya datang sebagai" di formulir publik. Golongan bawaan: Dinas
 * atau pengawas = Khusus, selain itu Umum.
 */
enum JenisTamu: string
{
    case OrangTua = 'orang_tua';
    case Dinas = 'dinas';
    case Instansi = 'instansi';
    case Lainnya = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::OrangTua => 'Orang tua/wali siswa',
            self::Dinas => 'Dinas atau pengawas',
            self::Instansi => 'Instansi, kampus, atau perusahaan',
            self::Lainnya => 'Lainnya',
        };
    }

    public function golonganBawaan(): GolonganTamu
    {
        return $this === self::Dinas ? GolonganTamu::Khusus : GolonganTamu::Umum;
    }

    /**
     * @return array<string, string>
     */
    public static function pilihan(): array
    {
        return array_column(array_map(fn (self $jenis): array => [$jenis->value, $jenis->label()], self::cases()), 1, 0);
    }
}
