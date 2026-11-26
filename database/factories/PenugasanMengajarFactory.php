<?php

namespace Database\Factories;

use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\People\Models\Ptk;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Plain rows that keep the database rules: the rombel belongs to the
 * semester's school year, and tahun_ajaran_id copies it. Pass a semester
 * (for()) or a rombel when a test depends on them; the rombel is then made
 * in the semester's school year. PenugasanMengajarService checks the rest.
 *
 * @extends Factory<PenugasanMengajar>
 */
#[UseModel(PenugasanMengajar::class)]
class PenugasanMengajarFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'semester_id' => Semester::factory(),
            'tahun_ajaran_id' => fn (array $attributes): int => (int) Semester::query()->findOrFail($attributes['semester_id'])->tahun_ajaran_id,
            'rombel_id' => fn (array $attributes): int => (int) Rombel::factory()->create(['tahun_ajaran_id' => $attributes['tahun_ajaran_id']])->getKey(),
            'mata_pelajaran_id' => MataPelajaran::factory(),
            'ptk_id' => Ptk::factory(),
            'jp' => 4,
            'tanggal_selesai' => null,
            'catatan_selesai' => null,
        ];
    }
}
