<?php

namespace Database\Factories;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KelompokPinjaman>
 */
#[UseModel(KelompokPinjaman::class)]
class KelompokPinjamanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'buku_id' => Buku::factory(),
            'rombel_id' => Rombel::factory(),
            'tahun_ajaran_id' => fn (array $atribut): int => (int) Rombel::query()->findOrFail($atribut['rombel_id'])->tahun_ajaran_id,
            'tanggal_pinjam' => '2026-12-07',
            'jatuh_tempo' => '2026-12-07',
            'dicatat_oleh' => User::factory(),
            'keterangan' => null,
        ];
    }
}
