<?php

namespace App\Domains\BukuTamu\Services;

use App\Domains\Foundation\Services\PembatasPercobaanMasuk;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Batas kiriman formulir publik per alamat IP, satu-satunya tempat angkanya.
 * Sengaja longgar karena tamu sering berbagi WiFi sekolah. Saat batas
 * tercapai, satu peringatan per jendela dicatat di log (hanya alamat IP,
 * tanpa isi formulir).
 */
class PembatasKirimanTamu
{
    public const int BATAS = 60;

    public const int JENDELA_DETIK = 600;

    public function __construct(private PembatasPercobaanMasuk $alamat) {}

    /**
     * Menghitung satu kiriman. Mengembalikan false bila sudah melewati batas.
     */
    public function boleh(string $ip): bool
    {
        $kunci = 'buku-tamu:'.$this->alamat->normalisasiIp($ip);

        if (RateLimiter::tooManyAttempts($kunci, self::BATAS)) {
            if (Cache::add($kunci.':dilaporkan', true, self::JENDELA_DETIK)) {
                Log::warning('Buku tamu: batas kiriman per alamat tercapai.', ['ip' => $ip, 'batas' => self::BATAS, 'jendela_detik' => self::JENDELA_DETIK]);
            }

            return false;
        }

        RateLimiter::hit($kunci, self::JENDELA_DETIK);

        return true;
    }
}
