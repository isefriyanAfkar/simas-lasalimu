<?php

namespace Database\Factories;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\TujuanKunjungan;
use App\Domains\Perpustakaan\Models\Kunjungan;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Kunjungan siswa yang masih berlaku (dengan rombel dan tahun ajaran saat
 * dicatat). Pakai untukPtk() dan dibatalkan() untuk keadaan lain. Tidak
 * menjalankan aturan KunjunganService.
 *
 * @extends Factory<Kunjungan>
 */
#[UseModel(Kunjungan::class)]
class KunjunganFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'siswa_id' => Siswa::factory(),
            'ptk_id' => null,
            'rombel_id' => Rombel::factory(),
            'tahun_ajaran_id' => fn (array $atribut): int => (int) Rombel::query()->findOrFail($atribut['rombel_id'])->tahun_ajaran_id,
            'tujuan' => TujuanKunjungan::MembacaBuku,
            'tanggal' => '2026-12-21',
            'waktu' => '2026-12-21 08:00:00',
            'dicatat_oleh' => User::factory(),
            'dibatalkan_pada' => null,
            'dibatalkan_oleh' => null,
        ];
    }

    public function untukPtk(): static
    {
        return $this->state([
            'siswa_id' => null,
            'ptk_id' => Ptk::factory(),
            'rombel_id' => null,
            'tahun_ajaran_id' => fn (): int => (int) Rombel::factory()->create()->tahun_ajaran_id,
        ]);
    }

    public function dibatalkan(): static
    {
        return $this->state(fn (array $atribut): array => [
            'dibatalkan_pada' => $atribut['waktu'],
            'dibatalkan_oleh' => User::factory(),
        ]);
    }
}
