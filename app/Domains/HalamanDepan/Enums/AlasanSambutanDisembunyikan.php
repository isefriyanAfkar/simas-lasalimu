<?php

namespace App\Domains\HalamanDepan\Enums;

/**
 * Sebab teks atau foto sambutan yang sudah diisi tidak ditampilkan.
 */
enum AlasanSambutanDisembunyikan: string
{
    case TanpaKepalaSekolah = 'tanpa_kepala_sekolah';
    case KepalaSekolahBerganti = 'kepala_sekolah_berganti';

    public function pesan(): string
    {
        return match ($this) {
            self::TanpaKepalaSekolah => 'Disembunyikan karena Pengaturan Sekolah belum memuat kepala sekolah yang aktif.',
            self::KepalaSekolahBerganti => 'Disembunyikan karena diisi saat kepala sekolahnya berbeda dari yang sekarang. Ganti isian ini supaya tampil lagi.',
        };
    }
}
