<?php

namespace Database\Factories;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A student who arrived on time by scan, on a date from 2100 onwards (one
 * day further per row, so no two rows of one student share a date).
 *
 * @extends Factory<PresensiHarian>
 */
#[UseModel(PresensiHarian::class)]
class PresensiHarianFactory extends Factory
{
    private static int $urutan = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kelompok' => KelompokPresensi::Siswa,
            'siswa_id' => Siswa::factory(),
            'ptk_id' => null,
            'tanggal' => now()->setDate(2100, 1, 1)->addDays(self::$urutan++)->toDateString(),
            'status' => StatusPresensi::Hadir,
            'jam_masuk' => '07:00:00',
            'jam_pulang' => null,
            'menit_terlambat' => 0,
            'sumber' => SumberPresensi::Scan,
            'keterangan' => null,
            'rombel_id' => null,
        ];
    }
}
