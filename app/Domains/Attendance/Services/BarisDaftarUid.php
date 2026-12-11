<?php

namespace App\Domains\Attendance\Services;

/**
 * Satu baris layar Daftar UID: siswa aktif anggota rombel, UID RFID
 * aktifnya (null kalau belum punya), dan apakah ia punya kartu QR aktif.
 */
final readonly class BarisDaftarUid
{
    public function __construct(
        public int $siswaId,
        public string $nama,
        public string $nis,
        public ?string $uidAktif,
        public bool $punyaQrAktif,
    ) {}
}
