<?php

namespace Database\Factories;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris polos; SkorsingService yang memeriksa aturan (hak, tumpang tindih,
 * tahun ajaran), pabrik tidak. tahun_ajaran_id mengikuti rombel.
 *
 * @extends Factory<SkorsingSiswa>
 */
#[UseModel(SkorsingSiswa::class)]
class SkorsingSiswaFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'siswa_id' => Siswa::factory(),
            'rombel_id' => Rombel::factory(),
            'tahun_ajaran_id' => fn (array $attributes): int => (int) Rombel::query()->whereKey($attributes['rombel_id'])->value('tahun_ajaran_id'),
            'tanggal_mulai' => '2026-11-23',
            'tanggal_selesai' => '2026-11-27',
            'tindak_lanjut_poin_id' => null,
            'catatan' => null,
            'dicatat_oleh' => User::factory(),
        ];
    }

    /**
     * Skorsing yang sudah dibatalkan.
     */
    public function dibatalkan(?User $pembatal = null): static
    {
        return $this->state(fn (): array => [
            'dibatalkan_pada' => now(),
            'dibatalkan_oleh' => $pembatal?->getKey() ?? User::factory(),
            'alasan_batal' => 'Salah catat',
        ]);
    }
}
