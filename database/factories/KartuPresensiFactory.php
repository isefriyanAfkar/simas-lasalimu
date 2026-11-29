<?php

namespace Database\Factories;

use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An active RFID card of a new active student, with a code already in the
 * form KodeKartu::normalkanRfid gives (uppercase hexadecimal, no leading
 * zero), unique per row.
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
            'kode' => strtoupper(dechex(0xA0000000 + self::$urutan++)),
            'siswa_id' => Siswa::factory(),
            'ptk_id' => null,
        ];
    }

    public function nonaktif(): static
    {
        return $this->state(['dinonaktifkan_pada' => now(), 'alasan_nonaktif' => AlasanNonaktifKartu::Hilang]);
    }
}
