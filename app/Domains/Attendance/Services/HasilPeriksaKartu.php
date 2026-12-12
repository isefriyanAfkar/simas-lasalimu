<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\StatusPeriksaKartu;
use Carbon\CarbonInterface;

/**
 * Hasil PemeriksaKartu::periksa. Isinya tergantung status: tidakSah
 * membawa bacaan asli dan alasannya; tidakTerdaftar hanya kode yang dibaca
 * (bentuk normal); aktif membawa jenis, kode yang boleh tampil (UID utuh,
 * kode QR tersamar), nama, path foto, keterangan (rombel atau guru/staf),
 * dan status orangnya, serta id akun pemilik (userId) untuk tautan foto
 * bertanda tangan presensi.foto; nonaktif membawa yang sama untuk pemilik terakhir,
 * ditambah alasan dan waktu dinonaktifkan. Kartu yang dikenali tidak
 * membawa bacaan yang dipindai, supaya kode QR utuh tidak ikut terbawa.
 */
final readonly class HasilPeriksaKartu
{
    public function __construct(
        public StatusPeriksaKartu $status,
        public ?string $bacaan = null,
        public ?string $alasanTidakSah = null,
        public ?string $kodeDibaca = null,
        public ?JenisKartu $jenis = null,
        public ?string $kodeTampil = null,
        public ?string $namaPemilik = null,
        public ?string $pathFoto = null,
        public ?int $userId = null,
        public ?string $keteranganPemilik = null,
        public ?string $statusPemilik = null,
        public ?AlasanNonaktifKartu $alasanNonaktif = null,
        public ?CarbonInterface $dinonaktifkanPada = null,
    ) {}
}
