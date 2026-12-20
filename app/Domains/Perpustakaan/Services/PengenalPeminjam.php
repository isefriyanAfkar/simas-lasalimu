<?php

namespace App\Domains\Perpustakaan\Services;

/**
 * Kontrak pengenal peminjam dari kode yang dipindai (kartu presensi). Diisi
 * Attendance (PengenalPeminjamDariKartu, memakai PengenalKartu) dan diikat
 * di AppServiceProvider, sehingga Perpustakaan tidak membaca tabel kartu.
 * Kartu yang tidak aktif dan pemegang yang tidak aktif selalu ditolak.
 */
interface PengenalPeminjam
{
    /**
     * Pesan penolakan yang mungkin: "Kartu tidak dikenal.", "Kartu ini
     * sudah dinonaktifkan.", dan "Pemilik kartu tidak berstatus aktif."
     */
    public function kenali(string $dibaca): PeminjamDikenali;
}
