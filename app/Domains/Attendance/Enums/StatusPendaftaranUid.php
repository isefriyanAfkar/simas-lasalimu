<?php

namespace App\Domains\Attendance\Enums;

/**
 * Hasil pendaftaran UID untuk seseorang: UID tersimpan sebagai kartu baru,
 * UID itu sudah aktif atas nama orang yang sama (tidak ada yang berubah),
 * atau petugas harus mengonfirmasi dulu karena ada kartu aktif yang akan
 * ditutup.
 */
enum StatusPendaftaranUid: string
{
    case Tersimpan = 'tersimpan';
    case SudahTerdaftar = 'sudah_terdaftar';
    case ButuhKonfirmasi = 'butuh_konfirmasi';
}
