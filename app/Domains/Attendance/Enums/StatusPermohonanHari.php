<?php

namespace App\Domains\Attendance\Enums;

/**
 * Keadaan satu tanggal dalam sebuah permohonan. Menunggu, Diterapkan, dan
 * Gagal dihitung aktif: satu siswa paling banyak punya satu yang aktif per
 * tanggal (kolom penanda_aktif).
 */
enum StatusPermohonanHari: string
{
    case Menunggu = 'menunggu';
    case Diterapkan = 'diterapkan';
    case Dilewati = 'dilewati';
    case Dibatalkan = 'dibatalkan';
    case Gagal = 'gagal';

    public function label(): string
    {
        return match ($this) {
            self::Menunggu => 'Menunggu harinya',
            self::Diterapkan => 'Diterapkan',
            self::Dilewati => 'Dilewati',
            self::Dibatalkan => 'Dibatalkan',
            self::Gagal => 'Gagal diterapkan',
        };
    }

    /**
     * @return list<self>
     */
    public static function yangAktif(): array
    {
        return [self::Menunggu, self::Diterapkan, self::Gagal];
    }
}
