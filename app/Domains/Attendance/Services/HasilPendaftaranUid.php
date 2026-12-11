<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\JenisKonfirmasiUid;
use App\Domains\Attendance\Enums\StatusPendaftaranUid;
use App\Domains\Attendance\Models\KartuPresensi;

/**
 * Hasil KartuPresensiService::daftarkanUid. Bila status tersimpan atau
 * sudahTerdaftar, $kartu adalah kartu RFID aktif orang itu. Bila
 * butuhKonfirmasi, tidak ada yang ditulis; $jenisKonfirmasi dan data
 * tampilannya (nama orang, UID lama, UID baru, pemilik lama beserta
 * statusnya) dipakai layar untuk meminta konfirmasi, dan $konfirmasi dibawa
 * kembali pada langkah kedua.
 */
final readonly class HasilPendaftaranUid
{
    private function __construct(
        public StatusPendaftaranUid $status,
        public string $namaOrang,
        public string $uidBaru,
        public ?KartuPresensi $kartu = null,
        public ?JenisKonfirmasiUid $jenisKonfirmasi = null,
        public ?KonfirmasiUid $konfirmasi = null,
        public ?string $uidLama = null,
        public ?string $pemilikLama = null,
        public ?string $statusPemilikLama = null,
    ) {}

    public static function tersimpan(KartuPresensi $kartu, string $namaOrang): self
    {
        return new self(StatusPendaftaranUid::Tersimpan, $namaOrang, $kartu->kode, kartu: $kartu);
    }

    public static function sudahTerdaftar(KartuPresensi $kartu, string $namaOrang): self
    {
        return new self(StatusPendaftaranUid::SudahTerdaftar, $namaOrang, $kartu->kode, kartu: $kartu);
    }

    public static function butuhKonfirmasi(
        JenisKonfirmasiUid $jenis,
        KonfirmasiUid $konfirmasi,
        string $namaOrang,
        string $uidBaru,
        ?string $uidLama,
        ?string $pemilikLama,
        ?string $statusPemilikLama,
    ): self {
        return new self(StatusPendaftaranUid::ButuhKonfirmasi, $namaOrang, $uidBaru, null, $jenis, $konfirmasi, $uidLama, $pemilikLama, $statusPemilikLama);
    }
}
