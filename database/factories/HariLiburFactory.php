<?php

namespace Database\Factories;

use App\Domains\Attendance\Models\HariLibur;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A one-day holiday for everyone, on a date far from the dates tests use
 * (2100 onwards, one day further per row).
 *
 * @extends Factory<HariLibur>
 */
#[UseModel(HariLibur::class)]
class HariLiburFactory extends Factory
{
    private static int $urutan = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $tanggal = now()->setDate(2100, 1, 1)->addDays(self::$urutan++)->toDateString();

        return [
            'nama' => 'Hari Libur '.self::$urutan,
            'tanggal_mulai' => $tanggal,
            'tanggal_selesai' => $tanggal,
            'kelompok' => null,
        ];
    }
}
