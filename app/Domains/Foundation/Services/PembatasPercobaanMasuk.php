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
 * - Rem per IP saja: 60 per menit, supaya tebak massal dari satu alamat
 *   tetap tertahan walau namanya berganti-ganti. Yang dihitung hanya
 *   percobaan gagal dan setiap penolakan karena terkunci (oleh batas nama
 *   maupun oleh rem IP ini). Masuk berhasil tidak dihitung dan tidak
 *   mengosongkan rem ini, jadi 40-50 guru yang masuk bersamaan dari satu
 *   WiFi sekolah saat pelatihan tidak menghabiskannya.
 * - IP di kedua kunci dinormalisasi lebih dulu (normalisasiIp): IPv6
 *   dihitung per blok /64, IPv4-mapped sama dengan IPv4-nya.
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
     * pengguna dan IP sudah melewati batas gagalnya. Penolakan itu dihitung
     * ke rem per IP; percobaan yang lolos belum dihitung (baru dihitung di
     * catatGagal kalau ternyata gagal).
     *
     * @throws ValidationException
     */
    public function periksa(string $username, string $ip): void
    {
        $kunciIp = $this->kunciIp($ip);

        if (RateLimiter::tooManyAttempts($kunciIp, self::BATAS_PERCOBAAN_PER_IP)) {
            $this->tolak($kunciIp, $kunciIp);
        }

        $kunciNama = $this->kunciNama($username, $ip);

        if (RateLimiter::tooManyAttempts($kunciNama, self::BATAS_GAGAL_PER_NAMA)) {
            $this->tolak($kunciNama, $kunciIp);
        }
    }

    /**
     * Mencatat satu percobaan gagal untuk pasangan nama pengguna dan IP,
     * dan untuk rem per IP.
     */
    public function catatGagal(string $username, string $ip): void
    {
        RateLimiter::hit($this->kunciNama($username, $ip), self::DETIK_JENDELA);
        RateLimiter::hit($this->kunciIp($ip), self::DETIK_JENDELA);
    }

    /**
     * Masuk berhasil mengosongkan hitungan gagal pasangan nama pengguna
     * dan IP itu. Rem per IP tidak disentuh: tidak bertambah dan tidak
     * dikosongkan.
     */
    public function catatBerhasil(string $username, string $ip): void
    {
        RateLimiter::clear($this->kunciNama($username, $ip));
    }

    private function kunciNama(string $username, string $ip): string
    {
        return 'masuk-gagal:'.sha1(User::normalizeUsername($username).'|'.$this->normalisasiIp($ip));
    }

    private function kunciIp(string $ip): string
    {
        return 'masuk-ip:'.sha1($this->normalisasiIp($ip));
    }

    /**
     * Bentuk IP yang dipakai di kunci pembatas:
     * - IPv4 apa adanya;
     * - IPv4-mapped (::ffff:a.b.c.d) menjadi IPv4-nya, supaya alamat yang
     *   sama tidak mendapat dua jatah;
     * - IPv6 lain dipotong ke prefiks /64 (mis. 2001:db8:1:2::/64), karena
     *   satu pelanggan IPv6 memegang satu blok /64 dan bisa berganti alamat
     *   di dalamnya sesukanya. Bentuk tulisannya dibakukan lewat inet_ntop,
     *   jadi huruf besar atau penulisan tanpa singkatan tetap satu kunci;
     * - nilai yang bukan IP sah (mis. kosong) dipakai apa adanya.
     */
    private function normalisasiIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return $ip;
        }

        $biner = (string) inet_pton($ip);

        if (strlen($biner) === 4) {
            return $ip;
        }

        if (str_starts_with($biner, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($biner, 12));
        }

        return inet_ntop(substr($biner, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /**
     * Menghitung penolakan ini ke rem per IP, lalu menolak dengan sisa
     * detik kunci yang terkunci. Hitungan tambahan tidak memperpanjang
     * jendela rem IP yang sedang berjalan.
     *
     * @throws ValidationException
     */
    private function tolak(string $kunciTerkunci, string $kunciIp): never
    {
        RateLimiter::hit($kunciIp, self::DETIK_JENDELA);

        throw ValidationException::withMessages([
            'data.username' => 'Terlalu banyak percobaan masuk. Coba lagi dalam '.RateLimiter::availableIn($kunciTerkunci).' detik.',
        ]);
    }
}
