<?php

namespace App\Domains\Foundation\Settings;

use App\Domains\Attendance\Enums\FormatRfid;
use Spatie\LaravelSettings\Settings;

/**
 * Pengaturan presensi. Ditulis hanya lewat
 * App\Domains\Attendance\Services\PengaturanPresensiService.
 *
 * - mulai_berlaku: tanggal pertama (Y-m-d) presensi gerbang dihitung.
 *   Penutupan hari (alpa bagi yang tidak datang) tidak pernah sebelum
 *   tanggal ini; null berarti presensi belum dimulai.
 * - format_rfid: angka yang diketik pembaca RFID sekolah, dipakai untuk
 *   menyeragamkan nomor kartu yang dipindai.
 * - jurnal_mulai_berlaku: tanggal pertama (Y-m-d) jurnal mengajar ditutup
 *   (jam tidak terisi, alpa dan bolos presensi kelas). Null berarti belum
 *   ada penutupan jurnal.
 *
 * Docblock pada properti membuat spatie/laravel-settings berhenti memakai
 * tipe properti untuk cast (ia hanya membaca @var di docblock), jadi
 * catatannya ditaruh di sini.
 */
class PengaturanPresensi extends Settings
{
    public ?string $mulai_berlaku;

    public FormatRfid $format_rfid;

    public ?string $jurnal_mulai_berlaku;

    public static function group(): string
    {
        return 'presensi';
    }
}
