<?php

namespace Database\Factories;

use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Foundation\Enums\Hari;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris polos: Senin jam ke-1 dengan sebuah penugasan. Berikan versi dan
 * sumber yang semesternya sama kalau test bergantung padanya; RosterService
 * memeriksa aturan lainnya.
 *
 * @extends Factory<EntriRoster>
 */
#[UseModel(EntriRoster::class)]
class EntriRosterFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'versi_roster_id' => VersiRoster::factory(),
            'hari' => Hari::Senin,
            'jam_ke' => 1,
            'penugasan_mengajar_id' => PenugasanMengajar::factory(),
            'kelompok_mapel_pilihan_id' => null,
        ];
    }
}
