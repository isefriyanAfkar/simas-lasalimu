<?php

namespace App\Domains\Academic\Enums;

/**
 * Status yang disimpan pada sebuah versi roster: draf (masih disusun, boleh
 * diubah) atau terbit (berlaku mulai tanggalnya, isinya tidak berubah lagi).
 * Terjadwal, berlaku, dan sudah lewat adalah keadaan versi terbit menurut
 * tanggal, dihitung RosterService, bukan disimpan.
 */
enum StatusVersiRoster: string
{
    case Draf = 'draf';
    case Terbit = 'terbit';

    public function label(): string
    {
        return match ($this) {
            self::Draf => 'Draf',
            self::Terbit => 'Terbit',
        };
    }
}
