<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;

/**
 * Hasil PengenalPeminjam::kenali: siswa atau PTK pemilik kartu yang dibaca,
 * atau pesan penolakan berbahasa Indonesia (siswa dan PTK sama-sama null).
 * Syarat penempatan rombel di tahun ajaran aktif bagi siswa (P-3) diperiksa
 * PeminjamanService, bukan di sini.
 */
final readonly class PeminjamDikenali
{
    private function __construct(
        public ?Siswa $siswa,
        public ?Ptk $ptk,
        public ?string $pesanPenolakan,
    ) {}

    public static function siswa(Siswa $siswa): self
    {
        return new self($siswa, null, null);
    }

    public static function ptk(Ptk $ptk): self
    {
        return new self(null, $ptk, null);
    }

    public static function ditolak(string $pesan): self
    {
        return new self(null, null, $pesan);
    }

    public function diterima(): bool
    {
        return $this->pesanPenolakan === null;
    }
}
