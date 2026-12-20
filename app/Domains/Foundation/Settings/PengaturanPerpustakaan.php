<?php

namespace App\Domains\Foundation\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Pengaturan Perpustakaan. Ditulis hanya lewat
 * App\Domains\Perpustakaan\Services\PengaturanPerpustakaanService.
 *
 * - petugas_ptk_ids: id PTK aktif (guru atau tendik, satu atau lebih) yang
 *   menjadi Petugas Perpustakaan; tanpa duplikat, boleh kosong. Hak diturunkan
 *   dari sini lewat PetugasPerpustakaan, tanpa peran Spatie.
 * - batas_pinjam_siswa_hari: batas paling lama (hari sejak tanggal pinjam)
 *   jatuh tempo pinjaman perorangan siswa; awal 7, 1 sampai 30.
 *
 * - denda_terlambat_per_hari, denda_hilang, denda_rusak: nominal rupiah
 *   (0 sampai 10.000.000). Nominal 0 berarti jenis denda itu tidak ditagih.
 *   Nilai yang berlaku disalin ke setiap tagihan saat dibuat.
 * - denda_mulai_berlaku: tanggal Y-m-d pertama denda terlambat dihitung;
 *   kosong berarti tidak ada denda terlambat sama sekali.
 *
 * Docblock pada properti membuat spatie/laravel-settings berhenti memakai
 * tipe properti untuk cast, jadi catatannya ditaruh di sini.
 */
class PengaturanPerpustakaan extends Settings
{
    public array $petugas_ptk_ids;

    public int $batas_pinjam_siswa_hari;

    public int $denda_terlambat_per_hari;

    public int $denda_hilang;

    public int $denda_rusak;

    public ?string $denda_mulai_berlaku;

    public static function group(): string
    {
        return 'perpustakaan';
    }
}
