<?php

namespace App\Domains\Academic\Services;

/**
 * Hasil PdfRoster: isi PDF, jumlah halaman, halaman tempat setiap bagian
 * bertanda data-penanda di templat digambar (untuk memeriksa hari yang
 * utuh dan tanda tangan yang tidak terpisah dari legenda), ukuran bagian
 * itu (misalnya logo), dan ukuran huruf kisi yang dipakai.
 */
final readonly class HasilPdf
{
    /**
     * @param  array<string, list<int>>  $halaman  penanda => nomor halaman, urut
     * @param  array<string, array{lebar: float, tinggi: float}>  $ukuran  penanda => ukuran terbesar yang digambar, dalam point
     */
    public function __construct(
        public string $isi,
        public int $jumlahHalaman,
        public array $halaman,
        public float $ukuranHuruf = 0.0,
        public array $ukuran = [],
        public bool $dipecah = false,
    ) {}
}
