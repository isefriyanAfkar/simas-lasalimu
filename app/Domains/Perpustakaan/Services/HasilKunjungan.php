<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Perpustakaan\Models\Kunjungan;

/**
 * Hasil KunjunganService mencatat satu tap: kunjungan yang baru dicatat
 * (dicatat true), atau kunjungan sebelumnya bila orang itu tap lagi dalam
 * jedanya (dicatat false, tidak ada baris baru). nama adalah nama orangnya,
 * keterangan "Siswa X-A" atau "Guru/staf", pukul berbentuk HH.MM (pukul
 * kunjungan yang tercatat), dan pesan siap tampil.
 */
final readonly class HasilKunjungan
{
    public function __construct(
        public bool $dicatat,
        public Kunjungan $kunjungan,
        public string $nama,
        public string $keterangan,
        public string $pukul,
        public string $pesan,
    ) {}
}
