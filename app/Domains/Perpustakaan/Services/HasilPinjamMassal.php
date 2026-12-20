<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Perpustakaan\Models\KelompokPinjaman;

/**
 * Hasil satu pinjam massal: kelompok yang terbentuk, jumlah siswa yang
 * dipinjamkan, nama siswa yang dilewati karena sudah memegang judul yang
 * sama (P-6), siswa yang ditolak dengan alasannya (status atau akun tidak
 * aktif, aturan P-3 yang sama dengan pinjam perorangan), dan peringatan stok
 * (P-7) bila stok tidak mencukupi.
 */
final readonly class HasilPinjamMassal
{
    /**
     * @param  list<string>  $dilewati
     * @param  list<array{nama: string, alasan: string}>  $ditolak
     */
    public function __construct(
        public KelompokPinjaman $kelompok,
        public int $jumlahDipinjam,
        public array $dilewati,
        public ?string $peringatan,
        public array $ditolak = [],
    ) {}
}
