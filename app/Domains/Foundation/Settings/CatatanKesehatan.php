<?php

namespace App\Domains\Foundation\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Catatan pekerjaan terjadwal untuk halaman Kesehatan Server. Disimpan
 * di database supaya tidak hilang waktu cache dibersihkan (optimize:clear
 * atau pembaruan lewat scripts/perbarui.sh).
 *
 * - jadwal_terakhir: Unix timestamp saat schedule:run terakhir dimulai.
 * - penutupan_jurnal_terakhir: Unix timestamp saat penutupan jurnal
 *   terakhir berhasil diselesaikan tanpa galat.
 */
class CatatanKesehatan extends Settings
{
    public ?int $jadwal_terakhir = null;

    public ?int $penutupan_jurnal_terakhir = null;

    public static function group(): string
    {
        return 'catatan_kesehatan';
    }
}
