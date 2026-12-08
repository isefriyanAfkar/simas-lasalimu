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
 * Baris polos: kelompok tingkat XI untuk mapel berjenis pilihan;
 * KelompokMapelPilihanService yang memeriksa aturan. Nama dihitung
 * ("KLP 1", "KLP 2", ...) untuk seluruh proses test, jadi tidak pernah
 * bentrok. Nomor bawaannya nomor tertinggi semester, tingkat, dan mapel
 * itu ditambah satu, seperti yang ditetapkan Service.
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
            'nomor' => fn (array $atribut): int => (int) KelompokMapelPilihan::query()
                ->where('semester_id', $atribut['semester_id'])
                ->where('tingkat', $atribut['tingkat'] instanceof Tingkat ? $atribut['tingkat']->value : $atribut['tingkat'])
                ->where('mata_pelajaran_id', $atribut['mata_pelajaran_id'])
                ->max('nomor') + 1,
            'ptk_id' => Ptk::factory(),
            'jp' => 4,
            'kapasitas' => null,
        ];
    }
}
