<?php

namespace App\Domains\Foundation\Enums;

/**
 * Status dokumen resmi: draf disusun, menunggu persetujuan kepala sekolah,
 * disetujui, ditolak, atau dicabut. Ditolak dan Dicabut akhir; penyusun
 * membuat dokumen baru.
 */
enum StatusDokumen: string
{
    case Draf = 'draf';
    case Menunggu = 'menunggu';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';
    case Dicabut = 'dicabut';

    public function label(): string
    {
        return match ($this) {
            self::Draf => 'Draf',
            self::Menunggu => 'Menunggu persetujuan',
            self::Disetujui => 'Disetujui',
            self::Ditolak => 'Ditolak',
            self::Dicabut => 'Dicabut',
        };
    }

    /**
     * Dokumen aktif: masih bisa berlanjut (draf, menunggu, disetujui).
     * Paling banyak satu per jenis dan sumber.
     */
    public function aktif(): bool
    {
        return match ($this) {
            self::Draf, self::Menunggu, self::Disetujui => true,
            self::Ditolak, self::Dicabut => false,
        };
    }

    /**
     * @return list<self>
     */
    public static function yangAktif(): array
    {
        return array_values(array_filter(self::cases(), fn (self $status): bool => $status->aktif()));
    }
}
