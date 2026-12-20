<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\AksesPanelGuru;

/**
 * Pengisi kontrak AksesPanelGuru (Foundation), bertag "akses-panel-guru" di
 * AppServiceProvider: akun aktif yang PTK-nya Petugas Perpustakaan aktif
 * boleh membuka panel guru, guru maupun tendik. Hanya membaca.
 */
class AksesPanelGuruPetugasPerpustakaan implements AksesPanelGuru
{
    public function __construct(private PetugasPerpustakaan $petugasPerpustakaan) {}

    public function bolehMembuka(User $akun): bool
    {
        return $this->petugasPerpustakaan->akunAdalahPetugas($akun);
    }
}
