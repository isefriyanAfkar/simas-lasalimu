<?php

namespace Database\Factories;

use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KodeKartu;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Kartu RFID aktif milik siswa aktif baru, dengan kode berupa UID sepuluh
 * angka (nol di depan tetap, seperti KodeKartu::periksaUid), unik per baris.
 *
 * @extends Factory<KartuPresensi>
 */
#[UseModel(KartuPresensi::class)]
class KartuPresensiFactory extends Factory
{
    private static int $urutan = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'jenis' => JenisKartu::Rfid,
            'kode' => sprintf('%0'.KodeKartu::PANJANG_UID.'d', 900000000 + self::$urutan++),
            'siswa_id' => Siswa::factory(),
            'ptk_id' => null,
        ];
    }

    public function nonaktif(): static
    {
        return $this->state(['dinonaktifkan_pada' => now(), 'alasan_nonaktif' => AlasanNonaktifKartu::Hilang]);
    }
}
