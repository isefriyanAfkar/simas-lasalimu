<?php

namespace App\Domains\Attendance\Enums;

/**
 * Apa yang harus dikonfirmasi petugas sebelum UID didaftarkan: memindahkan
 * UID dari pemilik lama yang sudah tidak aktif, mengganti UID lama milik
 * orang itu sendiri, atau keduanya sekaligus.
 */
enum JenisKonfirmasiUid: string
{
    case Pindahkan = 'pindahkan';
    case Ganti = 'ganti';
    case PindahkanDanGanti = 'pindahkan_dan_ganti';

    public function label(): string
    {
        return match ($this) {
            self::Pindahkan => 'Pindahkan UID dari pemilik lama',
            self::Ganti => 'Ganti UID lama',
            self::PindahkanDanGanti => 'Pindahkan UID dari pemilik lama dan ganti UID lama',
        };
    }
}
