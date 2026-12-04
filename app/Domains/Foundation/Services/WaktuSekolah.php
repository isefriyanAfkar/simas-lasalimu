<?php

namespace App\Domains\Foundation\Services;

use Carbon\CarbonImmutable;

/**
 * The one way attendance and the lesson schedule read the clock. The application's time zone is
 * the school's (PengaturanSekolah::zona_waktu, applied at boot by
 * PengaturanSekolahService::terapkanZonaWaktu), so this is the school's
 * wall clock. Tests freeze it with CarbonImmutable::setTestNow().
 */
class WaktuSekolah
{
    public function sekarang(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('app.timezone'));
    }

    /**
     * Today's date at school, Y-m-d.
     */
    public function hariIni(): string
    {
        return $this->sekarang()->toDateString();
    }
}
