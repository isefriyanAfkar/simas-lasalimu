<?php

namespace App\Console\Commands;

use App\Domains\Attendance\Services\PenutupanJurnalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Dijadwalkan setiap 15 menit (routes/console.php). Menutup setiap tanggal
 * jurnal mengajar yang sudah lewat dan belum ditutup, termasuk yang
 * terlewat saat cron mati; lihat PenutupanJurnalService::jalankan(). Aman
 * dijalankan berulang.
 */
#[Signature('simas:tutup-jurnal')]
#[Description('Tutup jurnal mengajar tanggal yang sudah lewat: tandai jam tidak terisi, alpa, dan bolos')]
class TutupJurnal extends Command
{
    public function handle(PenutupanJurnalService $service): int
    {
        $hasil = $service->jalankan();

        if ($hasil === []) {
            $this->components->info('Tidak ada tanggal jurnal yang perlu ditutup.');
        }

        foreach ($hasil as $baris) {
            $this->components->info($baris['ada_pelajaran']
                ? "{$baris['tanggal']}: {$baris['tidak_terisi']} jam tidak terisi, {$baris['alpa']} alpa, {$baris['bolos']} bolos."
                : "{$baris['tanggal']}: tidak ada pelajaran.");
        }

        return self::SUCCESS;
    }
}
