<?php

namespace Database\Factories;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pinjaman perorangan siswa yang sedang dipinjam (dengan rombel dan tahun
 * ajaran saat dipinjam). Pakai untukPtk(), kembali(), dan hilang() untuk
 * keadaan lain. Tidak menjalankan aturan PeminjamanService.
 *
 * @extends Factory<Pinjaman>
 */
#[UseModel(Pinjaman::class)]
class PinjamanFactory extends Factory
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
            'jenis' => JenisPinjaman::SiswaPerorangan,
            'siswa_id' => Siswa::factory(),
            'ptk_id' => null,
            'rombel_id' => Rombel::factory(),
            'tahun_ajaran_id' => fn (array $atribut): int => (int) Rombel::query()->findOrFail($atribut['rombel_id'])->tahun_ajaran_id,
            'kelompok_pinjaman_id' => null,
            'tanggal_pinjam' => '2026-12-07',
            'jatuh_tempo' => '2026-12-14',
            'status' => StatusPinjaman::Dipinjam,
            'dicatat_oleh' => User::factory(),
        ];
    }

    public function untukPtk(): static
    {
        return $this->state([
            'jenis' => JenisPinjaman::Ptk,
            'siswa_id' => null,
            'ptk_id' => Ptk::factory(),
            'rombel_id' => null,
            'tahun_ajaran_id' => fn (): int => (int) Rombel::factory()->create()->tahun_ajaran_id,
        ]);
    }

    public function kembali(string $tanggal = '2026-12-08', KondisiKembali $kondisi = KondisiKembali::Baik): static
    {
        return $this->state([
            'status' => StatusPinjaman::Kembali,
            'tanggal_kembali' => $tanggal,
            'kondisi_kembali' => $kondisi,
        ]);
    }

    /**
     * Dinyatakan hilang pada revisi total buku yang diberikan.
     */
    public function hilang(int $revisiTotal = 0): static
    {
        return $this->state([
            'status' => StatusPinjaman::Hilang,
            'dinyatakan_hilang_pada' => '2026-12-09 10:00:00',
            'revisi_total_saat_hilang' => $revisiTotal,
        ]);
    }
}
