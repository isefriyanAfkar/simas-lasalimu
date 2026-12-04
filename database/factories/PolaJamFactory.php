<?php

namespace Database\Factories;

use App\Domains\Academic\Models\PolaJam;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A pattern with a unique name and no slots. Tests that need slots save the
 * pattern through PolaJamService, which owns the slot rules.
 *
 * @extends Factory<PolaJam>
 */
#[UseModel(PolaJam::class)]
class PolaJamFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nama' => 'Pola '.fake()->unique()->numerify('####'),
        ];
    }
}
