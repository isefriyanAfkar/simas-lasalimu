<?php

namespace App\Console\Commands;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dijadwalkan tiap 15 menit (routes/console.php). Menutup setiap hari
 * presensi yang sudah lewat batas dan belum ditutup, termasuk hari yang
 * terlewat saat cron mati; lihat PenutupanPresensiService::jalankan(). Izin
 * dan sakit yang sudah jatuh tempo diterapkan lebih dulu supaya tidak sempat
 * menjadi alpa; galatnya tidak menahan penutupan. Aman dijalankan ulang.
 */
#[Signature('simas:tutup-presensi')]
#[Description('Tutup hari presensi yang sudah lewat batas pulang: tandai alpa dan "tidak scan pulang"')]
class TutupPresensi extends Command
{
    public function handle(PenutupanPresensiService $service, PermohonanPresensiService $permohonan): int
    {
        try {
            $permohonan->terapkanYangJatuhTempo();
        } catch (Throwable $exception) {
            Log::error('Penerapan permohonan sebelum penutupan gagal.', ['galat' => $exception::class]);
        }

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
