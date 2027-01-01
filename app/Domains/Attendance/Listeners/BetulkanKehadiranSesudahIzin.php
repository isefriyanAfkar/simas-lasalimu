<?php

namespace App\Domains\Attendance\Listeners;

use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PresensiGerbang;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pendengar sinkron: setiap presensi gerbang siswa yang tercatat (tap,
 * manual, koreksi, atau alpa penutupan) membetulkan kehadiran kelas yang
 * masih menunggu sesudah izinnya dibatalkan
 * (PenutupanJurnalService::betulkanPembatalanIzin). Event dipancarkan sesudah
 * commit presensi, jadi kegagalan di sini tidak boleh menggagalkan presensi
 * yang sudah tersimpan: galatnya ditangkap, dicatat (tanpa data pribadi), dan
 * dilaporkan lewat report(). Baris yang terlewat dibetulkan lagi oleh
 * presensi berikutnya atau penutupan jurnal. Didaftarkan eksplisit di
 * AppServiceProvider.
 */
class BetulkanKehadiranSesudahIzin
{
    public function __construct(
        private PenutupanJurnalService $penutupanJurnal,
        private PresensiGerbang $presensiGerbang,
    ) {}

    public function saatPresensiTercatat(PresensiTercatat $event): void
    {
        try {
            $catatan = $this->presensiGerbang->siswaDanTanggal($event->presensiHarianId);

            if ($catatan !== null) {
                $this->penutupanJurnal->betulkanPembatalanIzin($catatan['tanggal'], $catatan['siswa_id']);
            }
        } catch (Throwable $galat) {
            Log::error('Kehadiran kelas sesudah izin dibatalkan gagal dibetulkan.', ['presensi_harian_id' => $event->presensiHarianId, 'exception' => $galat::class]);
            report($galat);
        }
    }
}
