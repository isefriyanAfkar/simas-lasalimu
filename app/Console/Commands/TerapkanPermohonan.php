<?php

namespace App\Console\Commands;

use App\Domains\Attendance\Services\PermohonanPresensiService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Dijadwalkan tiap 15 menit (routes/console.php): menerapkan izin dan sakit
 * yang tanggalnya sudah tiba, dan mencoba lagi yang gagal; lihat
 * PermohonanPresensiService::terapkanYangJatuhTempo(). Aman dijalankan ulang.
 */
#[Signature('simas:terapkan-permohonan')]
#[Description('Terapkan izin dan sakit yang sudah jatuh tempo ke presensi gerbang')]
class TerapkanPermohonan extends Command
{
    public function handle(PermohonanPresensiService $service): int
    {
        $hasil = $service->terapkanYangJatuhTempo();

        $this->components->info("{$hasil['diterapkan']} tanggal diterapkan, {$hasil['dilewati']} dilewati, {$hasil['gagal']} gagal.");

        return self::SUCCESS;
    }
}
