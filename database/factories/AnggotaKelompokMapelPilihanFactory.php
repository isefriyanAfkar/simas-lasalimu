<?php

namespace Database\Factories;

use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Plain rows that copy the group's semester and subject, as the foreign key
 * requires. KelompokMapelPilihanService checks the rest.
 *
 * @extends Factory<AnggotaKelompokMapelPilihan>
 */
#[UseModel(AnggotaKelompokMapelPilihan::class)]
class AnggotaKelompokMapelPilihanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kelompok_id' => KelompokMapelPilihan::factory(),
            'semester_id' => fn (array $attributes): int => KelompokMapelPilihan::query()->findOrFail($attributes['kelompok_id'])->semester_id,
            'mata_pelajaran_id' => fn (array $attributes): int => KelompokMapelPilihan::query()->findOrFail($attributes['kelompok_id'])->mata_pelajaran_id,
            'siswa_id' => Siswa::factory(),
        ];
    }
}
