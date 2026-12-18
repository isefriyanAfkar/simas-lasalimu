<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Models\PersetujuanDokumen;
use Closure;
use RuntimeException;

/**
 * Pembuat kode verifikasi persetujuan dokumen (isi QR): 20 byte acak
 * (random_bytes) dikodekan base32 huruf kecil (a-z, 2-7), tepat 32
 * karakter. Kode tidak bisa ditebak dan tidak memuat apa pun tentang
 * dokumen. baru() mengulang bila kode bentrok dengan persetujuan lain
 * (kolom kode_verifikasi juga unik di database).
 */
class KodeVerifikasi
{
    public const int PANJANG = 32;

    public const int PERCOBAAN_MAKSIMAL = 5;

    private const string ALFABET = 'abcdefghijklmnopqrstuvwxyz234567';

    /**
     * @param  (Closure(): string)|null  $pembangkit  pengganti acak() untuk test; null memakai random_bytes
     */
    public function __construct(private ?Closure $pembangkit = null) {}

    /**
     * Satu kode acak, belum diperiksa keunikannya.
     */
    public function acak(): string
    {
        if ($this->pembangkit !== null) {
            return ($this->pembangkit)();
        }

        $kode = '';
        $penampung = 0;
        $bit = 0;

        foreach (str_split(random_bytes(20)) as $karakter) {
            $penampung = ($penampung << 8) | ord($karakter);
            $bit += 8;

            while ($bit >= 5) {
                $bit -= 5;
                $kode .= self::ALFABET[($penampung >> $bit) & 31];
            }

            $penampung &= (1 << $bit) - 1;
        }

        return $kode;
    }

    /**
     * Kode yang belum dipakai persetujuan mana pun.
     *
     * @throws RuntimeException bila setelah beberapa percobaan tetap bentrok
     */
    public function baru(): string
    {
        for ($percobaan = 0; $percobaan < self::PERCOBAAN_MAKSIMAL; $percobaan++) {
            $kode = $this->acak();

            if (! PersetujuanDokumen::query()->where('kode_verifikasi', $kode)->exists()) {
                return $kode;
            }
        }

        throw new RuntimeException('Kode verifikasi bentrok berulang kali; coba lagi.');
    }
}
