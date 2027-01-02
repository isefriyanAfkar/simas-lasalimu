<?php

namespace App\Domains\HalamanDepan\Enums;

/**
 * Keadaan pendaftaran siswa baru di halaman depan. Tersembunyi: dimatikan
 * atau tanggalnya belum lengkap. Ditutup: lewat tanggal selesai; hanya
 * bagiannya yang masih tampil.
 */
enum StatusPendaftaran: string
{
    case Tersembunyi = 'tersembunyi';
    case AkanDibuka = 'akan_dibuka';
    case Dibuka = 'dibuka';
    case Ditutup = 'ditutup';

    /**
     * Apakah slide, menu, dan kartu akses cepat pendaftaran tampil.
     */
    public function dipromosikan(): bool
    {
        return $this === self::AkanDibuka || $this === self::Dibuka;
    }
}
