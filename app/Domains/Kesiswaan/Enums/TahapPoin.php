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
     * mengikuti bagian "Tahapan" tata tertib, termasuk ejaannya, kecuali
     * tahap 50 yang kalimatnya ditetapkan pengguna.
     */
    public function tindakan(): string
    {
        return match ($this) {
            self::Tahap25 => 'diberi peringatan tertulis oleh wali kelas dan BP',
            self::Tahap50 => 'dipanggil orang tua/wali, diberi peringatan tertulis oleh wali kelas',
            self::Tahap70 => 'di panggil orang tua/wali di diberi peringatan dan membuat perjanjian tertulis dan ditanda tangani oleh wali kelas, BP, Pembina Kesiswaan dan diketahui oleh kepala sekolah',
            self::Tahap80 => 'di panggil orang tua/wali diberi peringatan terakhir, membuat perjanjian tertulis diatas materai yang ditanda tangani oleh wali kelas, BP, Pembina Kesiswaan dan diketahui oleh Kepala Sekolah dan diberi sangsi SKORSING selama 1minggu. Apabila siswa melanggar perjanjian yang telah dibuat akan dikembalikan pada orang tua/dikeluarkan dari sekolah',
            self::Tahap100 => 'maka siswa bersangkutan dikembalikan ke orang tua/dikeluarkan dari sekolah',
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
