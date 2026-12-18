<?php

namespace Database\Factories;

use App\Domains\Foundation\Enums\StatusPersetujuan;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\PersetujuanDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris polos berstatus Sah dengan salinan contoh; sidik tidak dihitung
 * dari salinan (DokumenResmiService yang membuatnya dengan benar).
 *
 * @extends Factory<PersetujuanDokumen>
 */
#[UseModel(PersetujuanDokumen::class)]
class PersetujuanDokumenFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dokumen_resmi_id' => DokumenResmi::factory(),
            'kode_verifikasi' => fake()->unique()->regexify('[a-z2-7]{32}'),
            'salinan' => '{"versi_salinan":1}',
            'sidik' => hash('sha256', '{"versi_salinan":1}'),
            'penanda_tangan_ptk_id' => Ptk::factory(),
            'penanda_tangan_nama' => 'Dra. Hafida, S.Pd., Gr.',
            'penanda_tangan_nip' => null,
            'penanda_tangan_jabatan' => 'Kepala Sekolah',
            'disetujui_oleh' => User::factory(),
            'disetujui_pada' => now(),
            'status' => StatusPersetujuan::Sah,
            'dicabut_oleh' => null,
            'dicabut_pada' => null,
            'alasan_cabut' => null,
            'gugur_pada' => null,
        ];
    }
}
