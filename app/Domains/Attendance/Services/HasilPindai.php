<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\HasilScan;

/**
 * What the kiosk shows after a scan. $diterima is false only for a refused
 * scan; a repeat scan (ganda) is accepted. $pesan is the full sentence of a
 * refusal (or of an accepted scan), $status the short line in large type
 * ("Tepat waktu", "Terlambat 12 menit", "Pulang 14.05"). $nama and
 * $keterangan (rombel, or "Guru/Staf") are set when the card was
 * recognised; $userId is the holder's account, for the photo.
 */
final readonly class HasilPindai
{
    public function __construct(
        public bool $diterima,
        public HasilScan $hasil,
        public string $pesan,
        public string $status,
        public string $jam,
        public ?string $nama = null,
        public ?string $keterangan = null,
        public ?int $userId = null,
    ) {}
}
