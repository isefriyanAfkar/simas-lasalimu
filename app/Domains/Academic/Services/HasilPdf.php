<?php

namespace App\Domains\Academic\Services;

/**
 * Hasil PdfRoster: isi PDF, jumlah halaman, dan halaman tempat setiap
 * bagian bertanda data-penanda di templat digambar (untuk memeriksa hari
 * yang utuh dan tanda tangan yang tidak terpisah dari legenda).
 */
final readonly class HasilPdf
{
    /**
     * @param  array<string, list<int>>  $halaman  penanda => nomor halaman, urut
     */
    public function __construct(
        public string $isi,
        public int $jumlahHalaman,
        public array $halaman,
    ) {}
}
