<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\MetodeScan;
use App\Domains\Attendance\Models\KartuPresensi;

/**
 * Satu-satunya cara mengenali kode yang dipindai: pertama sebagai kode QR
 * buatan sistem, lalu sebagai UID RFID sepuluh angka (KodeKartu::periksaUid).
 * Bacaan yang bukan keduanya, termasuk bacaan heksadesimal, menjadi kartu
 * tak dikenal tanpa kode normal. Kartu aktif berkode sama didahulukan atas
 * yang sudah dinonaktifkan, jadi kartu nonaktif hanya dilaporkan kalau tidak
 * ada kartu aktif berkode itu. Pembacaan biasa tanpa kunci. Dipakai bersama
 * oleh semua jenis presensi.
 */
class PengenalKartu
{
    public function kenali(string $dibaca): KartuDikenali
    {
        $qr = KodeKartu::bentukQr($dibaca);

        if ($qr !== null && ($kartu = $this->cari($qr)) !== null) {
            return new KartuDikenali($kartu, $qr, MetodeScan::dari($kartu->jenis));
        }

        $rfid = KodeKartu::periksaUid($dibaca)->uid;

        if ($rfid !== null && ($kartu = $this->cari($rfid)) !== null) {
            return new KartuDikenali($kartu, $rfid, MetodeScan::dari($kartu->jenis));
        }

        return new KartuDikenali(null, $rfid ?? $qr, MetodeScan::TidakDikenal);
    }

    private function cari(string $kode): ?KartuPresensi
    {
        return KartuPresensi::query()
            ->with(['siswa.user', 'ptk.user'])
            ->where('kode', $kode)
            ->orderByRaw('dinonaktifkan_pada is not null')
            ->orderByDesc('id')
            ->first();
    }
}
