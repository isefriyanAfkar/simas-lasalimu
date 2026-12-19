<?php

namespace Database\Factories;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Enums\SifatSurat;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris polos tanpa dokumen resmi dan tanpa nomor; SuratKeluarService yang
 * memeriksa aturan, pabrik tidak.
 *
 * @extends Factory<SuratKeluar>
 */
#[UseModel(SuratKeluar::class)]
class SuratKeluarFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kode_surat_id' => KodeSurat::factory(),
            'hal' => 'Undangan rapat '.fake()->unique()->numerify('####'),
            'alamat_penerima' => "Yth. Kepala Dinas Pendidikan\ndi Tempat",
            'sifat' => SifatSurat::Biasa,
            'dokumen_resmi_id' => null,
            'tahun' => null,
            'urut' => null,
            'nomor' => null,
            'tanggal_nomor' => null,
            'dibuat_oleh' => User::factory(),
        ];
    }

    public function bernomor(int $tahun, int $urut, string $nomor, string $tanggal): static
    {
        return $this->state(['tahun' => $tahun, 'urut' => $urut, 'nomor' => $nomor, 'tanggal_nomor' => $tanggal]);
    }
}
