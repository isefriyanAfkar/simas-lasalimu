<?php

namespace Database\Factories;

use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tagihan denda rusak yang belum dibayar. Tidak menjalankan aturan
 * DendaService.
 *
 * @extends Factory<DendaPerpustakaan>
 */
#[UseModel(DendaPerpustakaan::class)]
class DendaPerpustakaanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pinjaman_id' => Pinjaman::factory(),
            'jenis' => JenisDenda::Rusak,
            'jumlah_hari' => null,
            'nominal' => 15000,
            'status' => StatusDenda::BelumDibayar,
            'dibuat_oleh' => User::factory(),
        ];
    }
}
