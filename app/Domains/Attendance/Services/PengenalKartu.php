<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\MetodeScan;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Settings\PengaturanPresensi;

/**
 * The one way to recognise a scanned code: as a system-made QR code first,
 * then as an RFID reading in the school's reader format (KodeKartu). An
 * active card with the code wins over deactivated ones, so a deactivated
 * card is only reported when no active card has its code. A plain read: no
 * lock. Shared by every kind of attendance.
 */
class PengenalKartu
{
    public function kenali(string $dibaca): KartuDikenali
    {
        $qr = KodeKartu::bentukQr($dibaca);

        if ($qr !== null && ($kartu = $this->cari($qr)) !== null) {
            return new KartuDikenali($kartu, $qr, MetodeScan::dari($kartu->jenis));
        }

        $rfid = KodeKartu::normalkanRfid($dibaca, app(PengaturanPresensi::class)->format_rfid);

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
