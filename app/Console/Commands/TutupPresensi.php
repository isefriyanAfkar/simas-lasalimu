<?php

namespace App\Console\Commands;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Scheduled every 15 minutes (routes/console.php). Closes every attendance
 * day that is due and not closed yet, days missed while the cron was down
 * included; see PenutupanPresensiService::jalankan(). Safe to run again.
 */
#[Signature('simas:tutup-presensi')]
#[Description('Tutup hari presensi yang sudah lewat batas pulang: tandai alpa dan "tidak scan pulang"')]
class TutupPresensi extends Command
{
    public function handle(PenutupanPresensiService $service): int
    {
        $hasil = $service->jalankan();

        if ($hasil === []) {
            $this->components->info('Tidak ada hari presensi yang perlu ditutup.');
        }

        foreach ($hasil as $baris) {
            $kelompok = KelompokPresensi::from($baris['kelompok'])->label();

            $this->components->info($baris['hari_sekolah']
                ? "{$baris['tanggal']} {$kelompok}: {$baris['alpa']} alpa, {$baris['tanpa_pulang']} tanpa scan pulang."
                : "{$baris['tanggal']} {$kelompok}: bukan hari sekolah.");
        }

        return self::SUCCESS;
    }
}
