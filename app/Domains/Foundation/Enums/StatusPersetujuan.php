<?php

namespace App\Domains\Foundation\Enums;

/**
 * Status satu persetujuan dokumen: sah, dicabut kepala sekolah, atau gugur
 * karena isian dokumen diubah sesudah disetujui.
 */
enum StatusPersetujuan: string
{
    case Sah = 'sah';
    case Dicabut = 'dicabut';
    case Gugur = 'gugur';

    public function label(): string
    {
        return match ($this) {
            self::Sah => 'Sah',
            self::Dicabut => 'Dicabut',
            self::Gugur => 'Gugur',
        };
    }
}
