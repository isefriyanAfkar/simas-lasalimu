<?php

namespace Database\Factories;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An early-leaving day for students, on a date from 2100 onwards (one day
 * further per row, so no two rows share a date and group).
 *
 * @extends Factory<PengecualianWaktuPresensi>
 */
#[UseModel(PengecualianWaktuPresensi::class)]
class PengecualianWaktuPresensiFactory extends Factory
{
    private static int $urutan = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tanggal' => now()->setDate(2100, 1, 1)->addDays(self::$urutan++)->toDateString(),
            'kelompok' => KelompokPresensi::Siswa,
            'mulai_masuk' => '06:00:00',
            'batas_masuk' => '07:15:00',
            'mulai_pulang' => '10:00:00',
            'batas_pulang' => '12:00:00',
            'keterangan' => 'Pulang cepat',
        ];
    }
}
