<?php

namespace Database\Factories;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\People\Models\Ptk;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Plain active rows that copy the rombel's school year, as the foreign key
 * requires. WaliKelasService checks the rest.
 *
 * @extends Factory<WaliKelas>
 */
#[UseModel(WaliKelas::class)]
class WaliKelasFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'rombel_id' => Rombel::factory(),
            'tahun_ajaran_id' => fn (array $attributes): int => Rombel::query()->findOrFail($attributes['rombel_id'])->tahun_ajaran_id,
            'ptk_id' => Ptk::factory(),
            'tanggal_mulai' => fn (array $attributes): string => Rombel::query()->findOrFail($attributes['rombel_id'])->tahunAjaran->tanggal_mulai->toDateString(),
            'tanggal_selesai' => null,
            'catatan' => null,
        ];
    }
}
