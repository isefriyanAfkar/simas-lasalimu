<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setiap siswa atau PTK paling banyak memegang satu kartu RFID aktif dan satu
 * kartu QR aktif. Dua indeks unik pada (siswa_id, jenis, penanda_aktif) dan
 * (ptk_id, jenis, penanda_aktif) menjaganya di basis data: NULL pada siswa_id
 * atau ptk_id (kartu milik kelompok lain) dan NULL pada penanda_aktif (kartu
 * nonaktif) tidak pernah bentrok.
 *
 * Data diperiksa dulu; kalau ada orang dengan lebih dari satu kartu aktif
 * sejenis, migration berhenti dengan pesan yang mendaftar kartunya. Query
 * pemeriksaan dan perakitan pesannya (termasuk penyamaran kode QR) sengaja
 * disalin di sini, tanpa model, enum, atau Service aplikasi, supaya migration
 * tetap jalan walau kelas aplikasi kelak diubah atau dihapus. DDL MariaDB
 * tidak transaksional, jadi setiap indeks dibuat hanya bila belum ada dan
 * migration yang berhenti di tengah bisa dijalankan lagi.
 */
return new class extends Migration
{
    private const string INDEKS_SISWA = 'kartu_presensi_siswa_jenis_aktif_unique';

    private const string INDEKS_PTK = 'kartu_presensi_ptk_jenis_aktif_unique';

    public function up(): void
    {
        $pesan = $this->rakitPesan($this->cariBentrok());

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

    /**
     * Orang yang memegang lebih dari satu kartu aktif sejenis, dengan satu
     * query GROUP BY ... HAVING COUNT(*) > 1. Tabel bisa diganti supaya query
     * diuji pada tabel sementara tanpa indeks unik.
     *
     * @return list<array{jenis: string, siswa_id: int|null, ptk_id: int|null, kartu: list<array{id: int, kode: string}>}>
     */
    public function cariBentrok(string $tabel = 'kartu_presensi'): array
    {
        $hasil = [];

        $kelompok = DB::table($tabel)
            ->selectRaw("jenis, siswa_id, ptk_id, group_concat(id order by id separator ' ') as daftar_id, group_concat(kode order by id separator ' ') as daftar_kode")
            ->whereNull('dinonaktifkan_pada')
            ->groupBy('jenis', 'siswa_id', 'ptk_id')
            ->havingRaw('count(*) > 1')
            ->orderByRaw('siswa_id is null, siswa_id, ptk_id, jenis')
            ->get();

        foreach ($kelompok as $baris) {
            $daftarId = explode(' ', (string) $baris->daftar_id);
            $daftarKode = explode(' ', (string) $baris->daftar_kode);

            $hasil[] = [
                'jenis' => (string) $baris->jenis,
                'siswa_id' => $baris->siswa_id === null ? null : (int) $baris->siswa_id,
                'ptk_id' => $baris->ptk_id === null ? null : (int) $baris->ptk_id,
                'kartu' => array_map(
                    fn (string $id, string $kode): array => ['id' => (int) $id, 'kode' => $kode],
                    $daftarId,
                    $daftarKode,
                ),
            ];
        }

        return $hasil;
    }

    /**
     * Null kalau tidak ada baris yang bentrok. Kode kartu QR disamarkan:
     * "****" dan empat karakter terakhir.
     *
     * @param  list<array{jenis: string, siswa_id: int|null, ptk_id: int|null, kartu: list<array{id: int, kode: string}>}>  $baris
     */
    public function rakitPesan(array $baris): ?string
    {
        if ($baris === []) {
            return null;
        }

        $rincian = array_map(function (array $orang): string {
            $adalahQr = $orang['jenis'] === 'qr';
            $pemilik = $orang['siswa_id'] !== null ? "siswa_id {$orang['siswa_id']}" : "ptk_id {$orang['ptk_id']}";
            $kartu = array_map(
                fn (array $item): string => "kartu {$item['id']} (kode ".($adalahQr ? $this->samarkan($item['kode']) : $item['kode']).')',
                $orang['kartu'],
            );

            return '- Kartu '.($adalahQr ? 'QR' : 'RFID').", {$pemilik}: ".implode(', ', $kartu);
        }, $baris);

        return "Ada orang yang memegang lebih dari satu kartu aktif sejenis, sehingga indeks unik satu kartu aktif per jenis per orang tidak bisa dibuat. Nonaktifkan kartu yang berlebih, lalu jalankan migrate lagi. Rincian:\n".implode("\n", $rincian);
    }

    private function samarkan(string $kode): string
    {
        return str_starts_with($kode, '****') ? $kode : '****'.substr($kode, -4);
    }
};
