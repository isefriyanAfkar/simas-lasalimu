<?php

namespace Database\Factories;

use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris polos yang menunggu; siswanya mengikuti permohonan.
 *
 * @extends Factory<PermohonanPresensiHari>
 */
#[UseModel(PermohonanPresensiHari::class)]
class PermohonanPresensiHariFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'permohonan_presensi_id' => PermohonanPresensi::factory(),
            'siswa_id' => fn (array $attributes): ?int => PermohonanPresensi::query()->findOrFail($attributes['permohonan_presensi_id'])->siswa_id,
            'ptk_id' => null,
            'tanggal' => '2026-11-23',
        ];
    }
}
