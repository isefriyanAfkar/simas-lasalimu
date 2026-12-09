<?php

namespace Database\Factories;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\People\Models\Ptk;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Penunjukan pengganti untuk satu rombel di jam ke-1, untuk test yang
 * hanya butuh penunjukan yang ada (misalnya pemeriksaan pemakaian sebelum
 * hapus). Penunjukan sungguhan dibuat lewat JurnalMengajarService.
 *
 * @extends Factory<PenggantianGuru>
 */
#[UseModel(PenggantianGuru::class)]
class PenggantianGuruFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'semester_id' => Semester::factory(),
            'tanggal' => '2026-12-07',
            'jam_mulai_ke' => 1,
            'jam_selesai_ke' => 1,
            'rombel_id' => Rombel::factory(),
            'kelompok_mapel_pilihan_id' => null,
            'mata_pelajaran_id' => MataPelajaran::factory(),
            'ptk_asal_id' => Ptk::factory(),
            'ptk_pengganti_id' => Ptk::factory(),
            'alasan' => AlasanTidakTerlaksana::Sakit,
        ];
    }

    /**
     * Penunjukan untuk sebuah kelompok mapel pilihan.
     */
    public function kelompok(KelompokMapelPilihan $kelompok): static
    {
        return $this->state(fn (): array => [
            'semester_id' => $kelompok->semester_id,
            'rombel_id' => null,
            'kelompok_mapel_pilihan_id' => $kelompok->getKey(),
            'mata_pelajaran_id' => $kelompok->mata_pelajaran_id,
        ]);
    }
}
