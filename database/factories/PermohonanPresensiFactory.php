<?php

namespace Database\Factories;

use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\JenisPermohonan;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris polos: izin satu hari milik siswa baru. PermohonanPresensiService yang
 * memeriksa aturan (hak, rentang, tabrakan), pabrik tidak.
 *
 * @extends Factory<PermohonanPresensi>
 */
#[UseModel(PermohonanPresensi::class)]
class PermohonanPresensiFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'siswa_id' => Siswa::factory(),
            'ptk_id' => null,
            'tahun_ajaran_id' => TahunAjaran::factory(),
            'rombel_id' => null,
            'jenis' => JenisPermohonan::Izin,
            'tanggal_mulai' => '2026-11-23',
            'tanggal_selesai' => '2026-11-23',
            'alasan' => 'Acara keluarga',
            'diajukan_oleh' => User::factory(),
        ];
    }
}
