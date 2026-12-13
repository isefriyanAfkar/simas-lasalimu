<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Attendance\Services\PoinOtomatisAktif;

/**
 * Mengisi kontrak PoinOtomatisAktif (Attendance) dengan catatan poin
 * otomatis aktif dari PoinService. Diikat di AppServiceProvider. Hanya
 * membaca.
 */
class PoinOtomatisAktifDariPoin implements PoinOtomatisAktif
{
    public function __construct(private PoinService $poinService) {}

    public function sebelum(string $tanggal): array
    {
        return $this->poinService->ringkasCatatanOtomatisAktifSebelum($tanggal);
    }
}
