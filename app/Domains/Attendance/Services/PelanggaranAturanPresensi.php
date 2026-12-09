<?php

namespace App\Domains\Attendance\Services;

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

    public static function versiSudahBerlaku(): self
    {
        return new self('Versi ini sudah berlaku, jadi tidak bisa dibatalkan. Jadwalkan waktu baru kalau perlu diubah.');
    }

    public static function jadwalSudahDibatalkan(): self
    {
        return new self('Jadwal ini sudah dibatalkan.');
    }

    public static function bukanGuruAktif(): self
    {
        return new self('Hanya guru aktif yang bisa mengisi jurnal.');
    }

    public static function bukanJamMengajar(): self
    {
        return new self('Jam ini bukan jam mengajar Anda hari ini.');
    }

    public static function batasJurnalLewat(): self
    {
        return new self('Batas mengisi jurnal ini sudah lewat pukul 23.59. Minta operator membuka kuncinya.');
    }

    public static function jurnalBelumBolehDiisi(): self
    {
        return new self('Jurnal hanya bisa diisi pada hari pelajarannya.');
    }
}
