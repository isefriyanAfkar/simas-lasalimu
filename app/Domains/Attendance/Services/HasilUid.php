<?php

namespace App\Domains\Attendance\Services;

/**
 * Hasil KodeKartu::periksaUid: UID kartu RFID yang sah (tepat sepuluh
 * angka, nol di depan tetap), atau alasan penolakan berbahasa Indonesia.
 * Selalu membawa bacaan asli apa adanya (sebelum dibersihkan), supaya baris
 * yang ditolak, misalnya saat migrasi data kartu lama, dapat dicatat
 * bersama nilai aslinya dan tidak hilang diam-diam.
 */
final readonly class HasilUid
{
    private function __construct(
        public string $asli,
        public ?string $uid,
        public ?string $alasan,
    ) {}

    public static function diterima(string $asli, string $uid): self
    {
        return new self($asli, $uid, null);
    }

    public static function ditolak(string $asli, string $alasan): self
    {
        return new self($asli, null, $alasan);
    }

    /**
     * @phpstan-assert-if-true string $this->uid
     *
     * @phpstan-assert-if-false string $this->alasan
     */
    public function sah(): bool
    {
        return $this->uid !== null;
    }
}
