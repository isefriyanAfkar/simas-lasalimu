<?php

namespace Tests\Feature\Domains\Attendance;

use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\HasilPindai;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;

/**
 * Tap kartu sungguhan di kios, pada waktu tertentu (WIB). Perlu peran yang
 * sudah di-seed.
 */
trait TapKios
{
    private ?User $perangkatKios = null;

    private function tapKios(Siswa $siswa, string $waktu): HasilPindai
    {
        if ($this->perangkatKios === null) {
            $this->perangkatKios = User::factory()->create();
            $this->perangkatKios->assignRole(Peran::PerangkatPresensi->value);
        }

        $kartu = KartuPresensi::query()->where('siswa_id', $siswa->id)->first()
            ?? KartuPresensi::factory()->create(['siswa_id' => $siswa->id]);
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));

        return app(PresensiGerbangService::class)->pindai($this->perangkatKios, $kartu->kode);
    }
}
