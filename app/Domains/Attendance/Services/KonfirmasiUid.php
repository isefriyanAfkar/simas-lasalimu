<?php

namespace App\Domains\Attendance\Services;

/**
 * Apa yang dikonfirmasi petugas pada langkah pertama pendaftaran UID: id
 * kartu pemilik lama yang akan dipindahkan dan id kartu RFID lama orang itu
 * yang akan diganti (null kalau tidak ada). Langkah kedua membawanya kembali;
 * KartuPresensiService::daftarkanUid hanya menutup kartu kalau keadaan di
 * basis data masih persis sama.
 */
final readonly class KonfirmasiUid
{
    public function __construct(
        public ?int $kartuPindahId,
        public ?int $kartuGantiId,
    ) {}

    public function sama(self $lain): bool
    {
        return $this->kartuPindahId === $lain->kartuPindahId && $this->kartuGantiId === $lain->kartuGantiId;
    }

    public function kosong(): bool
    {
        return $this->kartuPindahId === null && $this->kartuGantiId === null;
    }
}
