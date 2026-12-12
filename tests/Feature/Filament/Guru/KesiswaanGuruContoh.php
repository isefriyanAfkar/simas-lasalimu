<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\People\Models\Ptk;
use Filament\Facades\Filament;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;

/**
 * Pelengkap PoinContoh untuk test halaman Kesiswaan di panel guru: akun
 * Pembina, kepala sekolah, dan wali kelas. Hari ini 26 November 2026.
 */
trait KesiswaanGuruContoh
{
    use PoinContoh;

    private function siapkanKesiswaanGuru(): void
    {
        app()->setLocale('id');
        $this->siapkanPoin();
        Filament::setCurrentPanel('guru');
    }

    private function akunPembina(): User
    {
        $akun = $this->akunGuru();
        $this->aturPengaturan(pembina: $akun->ptk);

        return $akun;
    }

    private function akunKepalaSekolah(): User
    {
        $akun = $this->akunGuru();
        $this->aturPengaturan(kepala: $akun->ptk);

        return $akun;
    }

    private function akunWaliKelas(Rombel $rombel): User
    {
        $akun = $this->akunGuru();
        app(WaliKelasService::class)->tetapkan($this->pelaku, $rombel, ['ptk_id' => $akun->ptk->id, 'tanggal_mulai' => '2026-07-13']);

        return $akun;
    }

    private function aturPengaturan(?Ptk $kepala = null, ?Ptk $pembina = null): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $kepala?->id ?? $pengaturan->kepala_sekolah_ptk_id;
        $pengaturan->pembina_kesiswaan_ptk_id = $pembina?->id ?? $pengaturan->pembina_kesiswaan_ptk_id;
        $pengaturan->save();
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);
    }
}
