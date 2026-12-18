<?php

namespace Database\Factories;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris polos berstatus Draf; DokumenResmiService yang memeriksa aturan
 * (hak, transisi, dokumen aktif ganda), pabrik tidak.
 *
 * @extends Factory<DokumenResmi>
 */
#[UseModel(DokumenResmi::class)]
class DokumenResmiFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'jenis' => 'jenis-uji',
            'sumber_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'status' => StatusDokumen::Draf,
            'isian' => ['catatan' => 'isian uji'],
            'penyusun_id' => User::factory(),
            'diajukan_pada' => null,
            'ditolak_oleh' => null,
            'ditolak_pada' => null,
            'catatan_tolak' => null,
        ];
    }

    public function menunggu(): static
    {
        return $this->state(fn (): array => ['status' => StatusDokumen::Menunggu, 'diajukan_pada' => now()]);
    }
}
