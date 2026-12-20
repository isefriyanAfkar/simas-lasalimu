<?php

namespace App\Domains\Attendance\Services;

use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\Perpustakaan\Services\PeminjamDikenali;
use App\Domains\Perpustakaan\Services\PengenalPeminjam;

/**
 * Pengisi kontrak PengenalPeminjam (Perpustakaan) dari kartu presensi: kode
 * yang dipindai dikenali lewat PengenalKartu, yang masih mengembalikan
 * kartu nonaktif, sehingga di sini ditolak lebih dulu. Pembacaan biasa
 * tanpa kunci. Hasil:
 * - bukan kode atau kartu tidak ada: "Kartu tidak dikenal.";
 * - kartu sudah dinonaktifkan: "Kartu ini sudah dinonaktifkan.";
 * - pemegang bukan siswa berstatus aktif atau PTK berstatus aktif, atau
 *   akun pemegang nonaktif: "Pemilik kartu tidak berstatus aktif.";
 * - selain itu siswa atau PTK pemegangnya.
 * Syarat penempatan rombel di tahun ajaran aktif tidak diperiksa di sini.
 */
class PengenalPeminjamDariKartu implements PengenalPeminjam
{
    public function __construct(private PengenalKartu $pengenalKartu) {}

    public function kenali(string $dibaca): PeminjamDikenali
    {
        $kartu = $this->pengenalKartu->kenali($dibaca)->kartu;

        if ($kartu === null) {
            return PeminjamDikenali::ditolak('Kartu tidak dikenal.');
        }

        if (! $kartu->aktif()) {
            return PeminjamDikenali::ditolak('Kartu ini sudah dinonaktifkan.');
        }

        $siswa = $kartu->siswa;

        if ($siswa !== null) {
            return $siswa->status === StatusSiswa::Aktif && $siswa->user->status_aktif
                ? PeminjamDikenali::siswa($siswa)
                : PeminjamDikenali::ditolak('Pemilik kartu tidak berstatus aktif.');
        }

        $ptk = $kartu->ptk;

        if ($ptk !== null && $ptk->status === StatusPtk::Aktif && $ptk->user->status_aktif) {
            return PeminjamDikenali::ptk($ptk);
        }

        return PeminjamDikenali::ditolak('Pemilik kartu tidak berstatus aktif.');
    }
}
