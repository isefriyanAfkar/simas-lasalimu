<?php

namespace Database\Factories;

use App\Domains\BukuTamu\Enums\GolonganTamu;
use App\Domains\BukuTamu\Enums\JenisTamu;
use App\Domains\BukuTamu\Models\Tamu;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tamu umum yang masih berlaku (bukan sampah). Tidak menjalankan aturan
 * BukuTamuService.
 *
 * @extends Factory<Tamu>
 */
#[UseModel(Tamu::class)]
class TamuFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'jenis' => JenisTamu::Instansi,
            'golongan' => GolonganTamu::Umum,
            'nama' => fake()->name(),
            'asal' => fake()->company(),
            'keperluan' => 'Kunjungan kerja',
            'jumlah_orang' => 1,
            'tanggal' => now()->toDateString(),
            'waktu' => now(),
        ];
    }

    public function khusus(): static
    {
        return $this->state(['jenis' => JenisTamu::Dinas, 'golongan' => GolonganTamu::Khusus]);
    }

    public function sampah(): static
    {
        return $this->state(['ditandai_sampah_pada' => now()]);
    }

    public function pada(string $tanggal, string $jam = '09:00'): static
    {
        return $this->state(['tanggal' => $tanggal, 'waktu' => "{$tanggal} {$jam}:00"]);
    }
}
