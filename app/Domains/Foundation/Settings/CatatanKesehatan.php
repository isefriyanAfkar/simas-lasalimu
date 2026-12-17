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
 * - penutupan_gerbang_terakhir: Unix timestamp saat penutupan presensi
 *   gerbang terakhir selesai tanpa pasangan (tanggal, kelompok) yang gagal.
 * - penutupan_gagal_pada, penutupan_gagal_jenis ('gerbang' atau 'jurnal'),
 *   dan penutupan_gagal_pesan: kegagalan penutupan terakhir (waktu dalam
 *   Unix timestamp, jenis, dan pesan galat satu baris paling banyak 200
 *   karakter). Ditampilkan hanya selama belum ada penutupan berhasil
 *   sesudahnya untuk jenis yang sama (KesehatanServer::penutupanGagalTerbuka).
 */
class CatatanKesehatan extends Settings
{
    public ?int $jadwal_terakhir = null;

    public ?int $penutupan_jurnal_terakhir = null;

    public ?int $penutupan_gerbang_terakhir = null;

    public ?int $penutupan_gagal_pada = null;

    public ?string $penutupan_gagal_jenis = null;

    public ?string $penutupan_gagal_pesan = null;

    public static function group(): string
    {
        return 'catatan_kesehatan';
    }
}
