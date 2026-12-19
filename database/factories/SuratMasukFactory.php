<?php

namespace Database\Factories;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Enums\SifatSurat;
use App\Domains\Persuratan\Models\SuratMasuk;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris polos dengan nomor agenda acak; SuratMasukService yang memeriksa
 * aturan dan memberi nomor agenda berurutan, pabrik tidak.
 *
 * @extends Factory<SuratMasuk>
 */
#[UseModel(SuratMasuk::class)]
class SuratMasukFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tahun' => 2026,
            'urut' => fake()->unique()->numberBetween(1, 900000),
            'tanggal_terima' => '2026-01-15',
            'nomor_surat' => fake()->unique()->numerify('800/###/DIKBUD/2026'),
            'tanggal_surat' => '2026-01-10',
            'instansi_pengirim' => 'Dinas Pendidikan Provinsi',
            'hal' => 'Undangan rapat koordinasi '.fake()->unique()->numerify('####'),
            'sifat' => SifatSurat::Biasa,
            'pengantar_nama' => null,
            'pengantar_hp' => null,
            'nomor_paket' => null,
            'penerima_nama' => null,
            'pindaian' => null,
            'dicatat_oleh' => User::factory(),
            'dibatalkan_pada' => null,
            'dibatalkan_oleh' => null,
            'alasan_batal' => null,
        ];
    }

    public function batal(string $alasan = 'Salah catat'): static
    {
        return $this->state(fn () => [
            'dibatalkan_pada' => now(),
            'dibatalkan_oleh' => User::factory(),
            'alasan_batal' => $alasan,
        ]);
    }
}
