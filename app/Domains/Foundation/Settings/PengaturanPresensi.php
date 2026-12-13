<?php

namespace App\Domains\Foundation\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Pengaturan presensi. Ditulis hanya lewat
 * App\Domains\Attendance\Services\PengaturanPresensiService.
 *
 * - mulai_berlaku: tanggal pertama (Y-m-d) presensi gerbang dihitung.
 *   Penutupan hari (alpa bagi yang tidak datang) tidak pernah sebelum
 *   tanggal ini; null berarti presensi belum dimulai.
 * - jurnal_mulai_berlaku: tanggal pertama (Y-m-d) jurnal mengajar ditutup
 *   (jam tidak terisi, alpa dan bolos presensi kelas). Null berarti belum
 *   ada penutupan jurnal.
 * - poin_mulai_berlaku: tanggal pertama (Y-m-d) poin otomatis (alpa,
 *   terlambat, bolos) berlaku. Tanggal sebelumnya tidak menghasilkan poin
 *   otomatis. Null berarti poin otomatis belum berlaku sama sekali. Tidak
 *   boleh tanggal lampau saat diisi: masa sebelum titik nol sudah
 *   diwakili saldo awal dari aplikasi lama; hitung mundur berisiko
 *   menghitung alpa dua kali dan melempar banyak siswa ke tahap tinggi
 *   sekaligus.
 *
 * Docblock pada properti membuat spatie/laravel-settings berhenti memakai
 * tipe properti untuk cast (ia hanya membaca @var di docblock), jadi
 * catatannya ditaruh di sini.
 */
class PengaturanPresensi extends Settings
{
    public ?string $mulai_berlaku;

    public ?string $jurnal_mulai_berlaku;

    public ?string $poin_mulai_berlaku;

    public static function group(): string
    {
        return 'presensi';
    }
}
