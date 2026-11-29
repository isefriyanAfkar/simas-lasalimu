<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\KelompokPresensi;
use RuntimeException;

/**
 * A broken attendance rule that does not come from a form field; the screen
 * shows the message as a notification.
 */
class PelanggaranAturanPresensi extends RuntimeException
{
    public static function kartuSudahNonaktif(): self
    {
        return new self('Kartu ini sudah nonaktif.');
    }

    public static function hariTertutupJadiHariSekolah(string $tanggal, KelompokPresensi $kelompok): self
    {
        return new self("Presensi {$kelompok->label()} tanggal {$tanggal} sudah ditutup sebagai hari tanpa sekolah, jadi tidak bisa dijadikan hari sekolah lagi. Kalau memang ada sekolah pada tanggal itu, isi presensi manual.");
    }
}
