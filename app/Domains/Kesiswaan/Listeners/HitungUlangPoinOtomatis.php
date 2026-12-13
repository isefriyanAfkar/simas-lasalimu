<?php

namespace App\Domains\Kesiswaan\Listeners;

use App\Domains\Attendance\Events\KehadiranKelasBerubah;
use App\Domains\Attendance\Events\PresensiDihapus;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Kesiswaan\Services\PoinOtomatisService;
use Throwable;

/**
 * Pendengar sinkron (bukan antrean) untuk event presensi di Attendance:
 * menghitung ulang poin otomatis siswa yang presensinya berubah lewat
 * PoinOtomatisService::hitungUlang.
 * - PresensiTercatat: siswa dan tanggal catatan dicari lewat
 *   PresensiGerbang::siswaDanTanggal; catatan PTK diabaikan;
 * - KehadiranKelasBerubah dan PresensiDihapus: setiap siswa pada tanggal event.
 *
 * Ketiga event dipancarkan sesudah commit presensi, jadi poin dihitung dari
 * data yang sudah tersimpan. Kegagalan satu siswa tidak boleh membatalkan
 * atau menggagalkan presensi yang sudah tersimpan bagi pengguna, dan tidak
 * menghentikan siswa berikutnya: galatnya ditangkap per siswa dan dilaporkan
 * lewat report() (hanya id siswa dan tanggal di konteks log). Poin yang
 * terlewat diperbaiki oleh perintah hitung ulang harian (idempoten).
 * Didaftarkan eksplisit di AppServiceProvider.
 */
class HitungUlangPoinOtomatis
{
    public function __construct(
        private PoinOtomatisService $poinOtomatis,
        private PresensiGerbang $presensiGerbang,
    ) {}

    public function saatPresensiTercatat(PresensiTercatat $event): void
    {
        try {
            $catatan = $this->presensiGerbang->siswaDanTanggal($event->presensiHarianId);
        } catch (Throwable $galat) {
            report($galat);

            return;
        }

        if ($catatan === null) {
            return;
        }

        $this->hitungUlang($catatan['siswa_id'], $catatan['tanggal']);
    }

    public function saatKehadiranKelasBerubah(KehadiranKelasBerubah $event): void
    {
        foreach ($event->siswaId as $siswaId) {
            $this->hitungUlang($siswaId, $event->tanggal);
        }
    }

    public function saatPresensiDihapus(PresensiDihapus $event): void
    {
        foreach ($event->siswaId as $siswaId) {
            $this->hitungUlang($siswaId, $event->tanggal);
        }
    }

    private function hitungUlang(int $siswaId, string $tanggal): void
    {
        try {
            $this->poinOtomatis->hitungUlang($siswaId, $tanggal);
        } catch (Throwable $galat) {
            report($galat);
        }
    }
}
