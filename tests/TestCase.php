<?php

namespace Tests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Menjalankan $langkah pada $jamSekolah menurut zona waktu sekolah WITA,
     * sementara zona waktu bawaan PHP UTC. Pada pukul 00.00–07.59 WITA,
     * today() PHP masih tanggal kemarin; kode yang membaca hari ini lewat
     * WaktuSekolah tetap mendapat tanggal sekolah.
     *
     * @template T
     *
     * @param  Closure(): T  $langkah
     * @return T
     */
    protected function diJamSekolahWita(string $jamSekolah, Closure $langkah): mixed
    {
        config(['app.timezone' => 'Asia/Makassar']);
        $this->travelTo(CarbonImmutable::parse($jamSekolah, 'Asia/Makassar'));
        $zonaAsal = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            return $langkah();
        } finally {
            date_default_timezone_set($zonaAsal);
        }
    }
}
