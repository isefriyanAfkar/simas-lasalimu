<?php

namespace Database\Factories;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\Semester;
use App\Domains\People\Models\Ptk;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Plain rows: a group of tingkat XI for a subject of kind pilihan.
 * KelompokMapelPilihanService checks the rules. The name is counted
 * ("KLP 1", "KLP 2", ...) for the whole test process, so it never clashes.
 *
 * @extends Factory<KelompokMapelPilihan>
 */
#[UseModel(KelompokMapelPilihan::class)]
class KelompokMapelPilihanFactory extends Factory
{
    private static int $nomorBerikutnya = 1;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'semester_id' => Semester::factory(),
            'tingkat' => Tingkat::XI,
            'mata_pelajaran_id' => MataPelajaran::factory()->pilihan(),
            'nama' => 'KLP '.self::$nomorBerikutnya++,
            'ptk_id' => Ptk::factory(),
            'jp' => 4,
            'kapasitas' => null,
        ];
    }
}
