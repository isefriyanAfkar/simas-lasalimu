<?php

namespace Database\Factories;

use App\Domains\Academic\Enums\StatusVersiRoster;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris polos: draf kosong sebuah semester. RosterService memeriksa aturan
 * lainnya.
 *
 * @extends Factory<VersiRoster>
 */
#[UseModel(VersiRoster::class)]
class VersiRosterFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'semester_id' => Semester::factory(),
            'status' => StatusVersiRoster::Draf,
            'berlaku_mulai' => null,
            'disalin_dari_id' => null,
        ];
    }

    public function terbit(string $berlakuMulai): static
    {
        return $this->state(['status' => StatusVersiRoster::Terbit, 'berlaku_mulai' => $berlakuMulai]);
    }
}
