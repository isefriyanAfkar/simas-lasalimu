<?php

namespace App\Domains\Kesiswaan\Enums;

/**
 * Jenis catatan poin: pelanggaran menambah total poin pelanggaran dan
 * menentukan tahap tata tertib, prestasi dihitung terpisah dan tidak pernah
 * mengurangi poin pelanggaran.
 */
enum JenisPoin: string
{
    case Pelanggaran = 'pelanggaran';
    case Prestasi = 'prestasi';

    public function label(): string
    {
        return match ($this) {
            self::Pelanggaran => 'Pelanggaran',
            self::Prestasi => 'Prestasi',
        };
    }
}
