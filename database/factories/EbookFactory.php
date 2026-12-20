<?php

namespace Database\Factories;

use App\Domains\Perpustakaan\Models\Ebook;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ebook>
 */
#[UseModel(Ebook::class)]
class EbookFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'judul' => 'E-book '.fake()->unique()->numerify('######'),
            'url' => 'https://contoh.test/ebook/'.fake()->unique()->numerify('######'),
            'mata_pelajaran_id' => null,
            'tingkat' => null,
            'aktif' => true,
        ];
    }

    public function nonaktif(): static
    {
        return $this->state(['aktif' => false]);
    }
}
