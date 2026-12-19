<?php

namespace Database\Factories;

use App\Domains\Persuratan\Models\KodeSurat;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris yang sudah mengikuti aturan KodeSuratService: kode angka bertitik
 * tanpa garis miring, unik.
 *
 * @extends Factory<KodeSurat>
 */
#[UseModel(KodeSurat::class)]
class KodeSuratFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kode' => fake()->unique()->numerify('###.#.#'),
            'nama' => 'Klasifikasi '.fake()->unique()->numerify('####'),
            'aktif' => true,
        ];
    }

    public function nonaktif(): static
    {
        return $this->state(['aktif' => false]);
    }
}
