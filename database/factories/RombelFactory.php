<?php

namespace Database\Factories;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Plain rows; RombelService checks the school level, the factory does not.
 * Pass tingkat and penanda explicitly when a test depends on them.
 *
 * The default penanda is not random: it is counted Z00, Z01, ... ZZZ (Z and
 * two base-36 characters) for the whole test process, always 3 characters,
 * and starts again at Z00 after ZZZ. Penanda named explicitly in tests must
 * therefore not be 3 characters starting with Z. The school years from the
 * factory are unique, so two rombel made by the factory never share school
 * year, tingkat and penanda.
 *
 * @extends Factory<Rombel>
 */
#[UseModel(Rombel::class)]
class RombelFactory extends Factory
{
    private const int JUMLAH_PENANDA = 36 * 36;

    private static int $penandaBerikutnya = 0;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tahun_ajaran_id' => TahunAjaran::factory(),
            'tingkat' => Tingkat::X,
            'penanda' => 'Z'.strtoupper(str_pad(base_convert((string) (self::$penandaBerikutnya++ % self::JUMLAH_PENANDA), 10, 36), 2, '0', STR_PAD_LEFT)),
            'kapasitas' => null,
        ];
    }
}
