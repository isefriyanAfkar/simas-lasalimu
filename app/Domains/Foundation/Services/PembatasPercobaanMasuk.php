<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Pembatas percobaan masuk untuk halaman login panel admin dan panel guru.
 *
 * Semua guru di WiFi sekolah memakai satu IP publik, jadi pembatas bawaan
 * Filament (5 percobaan per menit per IP, semuanya dihitung) membuat
 * mereka saling mengunci. Aturan di sini:
 * - Kunci utama: nama pengguna (huruf kecil, tanpa spasi tepi) bersama IP.
 *   Hanya percobaan GAGAL yang dihitung, 5 per menit; masuk berhasil
 *   mengosongkan hitungan kunci itu.
 * - Rem per IP saja: 60 percobaan per menit, semua percobaan dihitung
 *   (berhasil maupun gagal), supaya tebak massal dari satu alamat tetap
 *   tertahan walau namanya berganti-ganti.
 * - Penolakan berupa galat validasi pada kolom nama pengguna dengan sisa
 *   detiknya.
 *
 * Alur pemanggil: periksa lebih dulu, lalu catatGagal atau catatBerhasil
 * sesuai hasil pengecekan kata sandi.
 */
class PembatasPercobaanMasuk
{
    public const int BATAS_GAGAL_PER_NAMA = 5;

    public const int BATAS_PERCOBAAN_PER_IP = 60;

    public const int DETIK_JENDELA = 60;

    /**
     * Menolak percobaan kalau IP sudah melewati remnya atau pasangan nama
     * pengguna dan IP sudah melewati batas gagalnya. Percobaan yang lolos
     * langsung dihitung ke rem per IP.
     *
     * @throws ValidationException
     */
    public function periksa(string $username, string $ip): void
    {
        $kunciIp = $this->kunciIp($ip);

        if (RateLimiter::tooManyAttempts($kunciIp, self::BATAS_PERCOBAAN_PER_IP)) {
            $this->tolak($kunciIp);
        }

        RateLimiter::hit($kunciIp, self::DETIK_JENDELA);

        $kunciNama = $this->kunciNama($username, $ip);

        if (RateLimiter::tooManyAttempts($kunciNama, self::BATAS_GAGAL_PER_NAMA)) {
            $this->tolak($kunciNama);
        }
    }

    /**
     * Mencatat satu percobaan gagal untuk pasangan nama pengguna dan IP.
     */
    public function catatGagal(string $username, string $ip): void
    {
        RateLimiter::hit($this->kunciNama($username, $ip), self::DETIK_JENDELA);
    }

    /**
     * Masuk berhasil mengosongkan hitungan gagal pasangan nama pengguna
     * dan IP itu.
     */
    public function catatBerhasil(string $username, string $ip): void
    {
        RateLimiter::clear($this->kunciNama($username, $ip));
    }

    private function kunciNama(string $username, string $ip): string
    {
        return 'masuk-gagal:'.sha1(User::normalizeUsername($username).'|'.$ip);
    }

    private function kunciIp(string $ip): string
    {
        return 'masuk-ip:'.sha1($ip);
    }

    /**
     * @throws ValidationException
     */
    private function tolak(string $kunci): never
    {
        throw ValidationException::withMessages([
            'data.username' => 'Terlalu banyak percobaan masuk. Coba lagi dalam '.RateLimiter::availableIn($kunci).' detik.',
        ]);
    }
}
