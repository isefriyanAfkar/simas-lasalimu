<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Perpustakaan\Models\Pinjaman;

/**
 * Hasil mencatat satu pinjaman perorangan: barisnya dan peringatan stok
 * (P-7) bila stok tidak mencukupi. Peringatan tidak menolak pinjaman.
 */
final readonly class HasilPinjam
{
    public function __construct(
        public Pinjaman $pinjaman,
        public ?string $peringatan,
    ) {}
}
