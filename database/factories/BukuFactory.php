<?php

namespace Database\Factories;

use App\Domains\Perpustakaan\Enums\JenisBuku;
use App\Domains\Perpustakaan\Models\Buku;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris yang sudah mengikuti aturan BukuService: aktif, total 10, revisi 0.
 *
 * @extends Factory<Buku>
 */
#[UseModel(Buku::class)]
class BukuFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'judul' => 'Buku '.fake()->unique()->numerify('######'),
            'pengarang' => null,
            'penerbit' => null,
            'tahun_terbit' => null,
            'jenis' => JenisBuku::Umum,
            'mata_pelajaran_id' => null,
            'tingkat' => null,
            'jumlah_total' => 10,
            'revisi_total' => 0,
            'total_dicatat_pada' => now(),
            'aktif' => true,
            'keterangan' => null,
        ];
    }

    public function paketSiswa(): static
    {
        return $this->state(['jenis' => JenisBuku::PaketSiswa]);
    }

    public function bukuGuru(): static
    {
        return $this->state(['jenis' => JenisBuku::BukuGuru]);
    }

    public function nonaktif(): static
    {
        return $this->state(['aktif' => false]);
    }

    public function total(int $jumlah): static
    {
        return $this->state(['jumlah_total' => $jumlah]);
    }
}
