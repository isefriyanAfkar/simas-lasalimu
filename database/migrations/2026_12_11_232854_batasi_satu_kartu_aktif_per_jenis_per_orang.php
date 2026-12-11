<?php

use App\Domains\Attendance\Services\PemeriksaKartuGanda;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Setiap siswa atau PTK paling banyak memegang satu kartu RFID aktif dan satu
 * kartu QR aktif. Dua indeks unik pada (siswa_id, jenis, penanda_aktif) dan
 * (ptk_id, jenis, penanda_aktif) menjaganya di basis data: NULL pada siswa_id
 * atau ptk_id (kartu milik kelompok lain) dan NULL pada penanda_aktif (kartu
 * nonaktif) tidak pernah bentrok.
 *
 * Data diperiksa dulu lewat PemeriksaKartuGanda; kalau ada orang dengan lebih
 * dari satu kartu aktif sejenis, migration berhenti dengan pesan yang
 * mendaftar kartunya. DDL MariaDB tidak transaksional, jadi setiap indeks
 * dibuat hanya bila belum ada dan migration yang berhenti di tengah bisa
 * dijalankan lagi.
 */
return new class extends Migration
{
    private const string INDEKS_SISWA = 'kartu_presensi_siswa_jenis_aktif_unique';

    private const string INDEKS_PTK = 'kartu_presensi_ptk_jenis_aktif_unique';

    public function up(): void
    {
        $pesan = (new PemeriksaKartuGanda)->rakitPesan((new PemeriksaKartuGanda)->cari());

        if ($pesan !== null) {
            throw new RuntimeException($pesan);
        }

        if (! Schema::hasIndex('kartu_presensi', self::INDEKS_SISWA, 'unique')) {
            Schema::table('kartu_presensi', function (Blueprint $table): void {
                $table->unique(['siswa_id', 'jenis', 'penanda_aktif'], self::INDEKS_SISWA);
            });
        }

        if (! Schema::hasIndex('kartu_presensi', self::INDEKS_PTK, 'unique')) {
            Schema::table('kartu_presensi', function (Blueprint $table): void {
                $table->unique(['ptk_id', 'jenis', 'penanda_aktif'], self::INDEKS_PTK);
            });
        }
    }

    public function down(): void
    {
        foreach ([self::INDEKS_SISWA, self::INDEKS_PTK] as $indeks) {
            if (Schema::hasIndex('kartu_presensi', $indeks, 'unique')) {
                Schema::table('kartu_presensi', function (Blueprint $table) use ($indeks): void {
                    $table->dropUnique($indeks);
                });
            }
        }
    }
};
