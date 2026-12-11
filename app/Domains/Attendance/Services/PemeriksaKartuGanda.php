<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use Illuminate\Support\Facades\DB;

/**
 * Pemeriksa data untuk migration indeks unik "satu kartu aktif per jenis per
 * orang". cari() mengambil orang yang memegang lebih dari satu kartu aktif
 * sejenis dengan satu query GROUP BY ... HAVING COUNT(*) > 1; rakitPesan()
 * menyusun pesan untuk pengguna dari hasilnya, dengan kode kartu QR
 * disamarkan seperti di log aktivitas (KartuPresensi::samarkan). Migration
 * melempar pesan itu alih-alih membiarkan basis data menolak indeksnya
 * dengan galat SQL.
 */
class PemeriksaKartuGanda
{
    /**
     * Tabel bisa diganti supaya query diuji pada tabel sementara tanpa indeks
     * unik.
     *
     * @return list<array{jenis: string, siswa_id: int|null, ptk_id: int|null, kartu: list<array{id: int, kode: string}>}>
     */
    public function cari(string $tabel = 'kartu_presensi'): array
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
     * Null kalau tidak ada baris yang bentrok.
     *
     * @param  list<array{jenis: string, siswa_id: int|null, ptk_id: int|null, kartu: list<array{id: int, kode: string}>}>  $baris
     */
    public function rakitPesan(array $baris): ?string
    {
        if ($baris === []) {
            return null;
        }

        $rincian = array_map(function (array $orang): string {
            $jenis = JenisKartu::from($orang['jenis']);
            $pemilik = $orang['siswa_id'] !== null ? "siswa_id {$orang['siswa_id']}" : "ptk_id {$orang['ptk_id']}";
            $kartu = array_map(
                fn (array $item): string => "kartu {$item['id']} (kode ".($jenis === JenisKartu::Qr ? KartuPresensi::samarkan($item['kode']) : $item['kode']).')',
                $orang['kartu'],
            );

            return "- Kartu {$jenis->label()}, {$pemilik}: ".implode(', ', $kartu);
        }, $baris);

        return "Ada orang yang memegang lebih dari satu kartu aktif sejenis, sehingga indeks unik satu kartu aktif per jenis per orang tidak bisa dibuat. Nonaktifkan kartu yang berlebih, lalu jalankan migrate lagi. Rincian:\n".implode("\n", $rincian);
    }
}
