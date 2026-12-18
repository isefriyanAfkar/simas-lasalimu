<?php

namespace App\Domains\Foundation\Enums;

/**
 * Status yang ditampilkan halaman verifikasi publik untuk sebuah kode:
 * Sah, Dicabut (dicabut kepala sekolah atau gugur karena diganti versi
 * yang lebih baru), atau Tidak ditemukan.
 */
enum StatusVerifikasi: string
{
    case Sah = 'sah';
    case Dicabut = 'dicabut';
    case TidakDitemukan = 'tidak-ditemukan';

    public function label(): string
    {
        return match ($this) {
            self::Sah => 'Sah',
            self::Dicabut => 'Dicabut',
            self::TidakDitemukan => 'Tidak ditemukan',
        };
    }
}
