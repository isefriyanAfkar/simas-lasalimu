<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Konfirmasi kata sandi sebelum aksi penting (menyetujui dan mencabut
 * dokumen resmi). Waktu konfirmasi terakhir disimpan di sesi dengan kunci
 * sendiri (bukan auth.password_confirmed_at milik Laravel, dan
 * auth.password_timeout tidak diubah); berlaku 15 menit sejak konfirmasi.
 *
 * Percobaan yang gagal dibatasi 5 per menit per akun (bukan per IP, karena
 * guru berbagi WiFi sekolah). Selama terkunci, kata sandi yang benar pun
 * ditolak. Kata sandi tidak pernah dicatat di log.
 */
class KonfirmasiKataSandi
{
    public const string KUNCI_SESI = 'konfirmasi_kata_sandi_pada';

    public const int MENIT_BERLAKU = 15;

    public const int BATAS_GAGAL = 5;

    public const int DETIK_JENDELA = 60;

    /**
     * Pesan tunggal untuk kata sandi yang kosong, apa pun keadaannya
     * (pertama kali maupun sesudah 15 menit habis).
     */
    public const string PESAN_KOSONG = 'Masukkan kata sandi Anda untuk melanjutkan.';

    public function __construct(private WaktuSekolah $waktuSekolah) {}

    /**
     * Apakah konfirmasi terakhir di sesi ini belum lewat 15 menit.
     */
    public function masihBerlaku(): bool
    {
        $pada = session(self::KUNCI_SESI);

        if (! is_int($pada)) {
            return false;
        }

        return $this->waktuSekolah->sekarang()->getTimestamp() - $pada <= self::MENIT_BERLAKU * 60;
    }

    /**
     * Memeriksa kata sandi dan menandai sesi bila benar.
     *
     * @throws ValidationException bila kata sandi kosong (tidak dihitung
     *                             sebagai percobaan gagal), terkunci, atau salah
     */
    public function konfirmasi(User $pengguna, string $kataSandi): void
    {
        if ($kataSandi === '') {
            throw ValidationException::withMessages(['kata_sandi' => self::PESAN_KOSONG]);
        }

        $kunci = 'konfirmasi-sandi:'.$pengguna->getKey();

        if (RateLimiter::tooManyAttempts($kunci, self::BATAS_GAGAL)) {
            $sisa = RateLimiter::availableIn($kunci);

            throw ValidationException::withMessages([
                'kata_sandi' => "Terlalu banyak percobaan. Coba lagi dalam {$sisa} detik.",
            ]);
        }

        if (! Hash::check($kataSandi, (string) $pengguna->getAuthPassword())) {
            RateLimiter::hit($kunci, self::DETIK_JENDELA);

            throw ValidationException::withMessages(['kata_sandi' => 'Kata sandi salah.']);
        }

        RateLimiter::clear($kunci);
        session([self::KUNCI_SESI => $this->waktuSekolah->sekarang()->getTimestamp()]);
    }
}
