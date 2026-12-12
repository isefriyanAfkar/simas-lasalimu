<?php

namespace App\Domains\Kesiswaan\Enums;

/**
 * Tahapan tata tertib menurut total poin pelanggaran seorang siswa dalam
 * satu tahun ajaran. Ambangnya tetap, jadi disimpan sebagai enum, bukan
 * data. Nilai case adalah ambangnya, urut dari yang terendah.
 *
 * Tahap yang berlaku adalah tahap tertinggi yang dicapai total poin
 * (untukTotal), walaupun tahap di bawahnya terlewat atau sudah ditindak.
 * Tahap 100 tidak mengubah status siswa: BK mencatat tindak lanjutnya,
 * lalu operator mengubah status ke Keluar secara manual.
 */
enum TahapPoin: int
{
    case Tahap25 = 25;
    case Tahap50 = 50;
    case Tahap70 = 70;
    case Tahap80 = 80;
    case Tahap100 = 100;

    /**
     * Total poin pelanggaran terendah yang mencapai tahap ini.
     */
    public function ambang(): int
    {
        return $this->value;
    }

    public function label(): string
    {
        return "Tahap {$this->value} poin";
    }

    /**
     * Tindak lanjut yang ditetapkan tata tertib untuk tahap ini. Teksnya
     * berasal dari bagian "Tahapan" tata tertib, dengan ejaan dan susunan
     * kalimat yang dirapikan atas persetujuan pengguna, dan ditulis
     * sebagai kalimat utuh yang diawali huruf kapital.
     */
    public function tindakan(): string
    {
        return match ($this) {
            self::Tahap25 => 'Diberi peringatan tertulis oleh wali kelas dan BK',
            self::Tahap50 => 'Dipanggil orang tua/wali, diberi peringatan tertulis oleh wali kelas',
            self::Tahap70 => 'Dipanggil orang tua/wali, diberi peringatan, dan membuat perjanjian tertulis yang ditandatangani wali kelas, BK, Pembina Kesiswaan, dan diketahui kepala sekolah',
            self::Tahap80 => 'Dipanggil orang tua/wali, diberi peringatan terakhir, membuat perjanjian tertulis bermeterai yang ditandatangani wali kelas, BK, Pembina Kesiswaan, dan diketahui kepala sekolah, serta skorsing selama 1 minggu. Bila melanggar perjanjian, siswa dikembalikan kepada orang tua/dikeluarkan dari sekolah',
            self::Tahap100 => 'Dikembalikan kepada orang tua/dikeluarkan dari sekolah',
        };
    }

    /**
     * Tahap tertinggi yang dicapai $total, atau null kalau belum mencapai
     * tahap pertama.
     */
    public static function untukTotal(int $total): ?self
    {
        $tercapai = null;

        foreach (self::cases() as $tahap) {
            if ($total >= $tahap->ambang()) {
                $tercapai = $tahap;
            }
        }

        return $tercapai;
    }
}
