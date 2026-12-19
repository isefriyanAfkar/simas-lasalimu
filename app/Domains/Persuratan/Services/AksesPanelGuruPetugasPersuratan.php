<?php

namespace App\Domains\Persuratan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\AksesPanelGuru;

/**
 * Pengisi kontrak AksesPanelGuru (Foundation), diikat di
 * AppServiceProvider: akun aktif yang PTK-nya Petugas Persuratan aktif
 * boleh membuka panel guru, guru maupun tendik. Hanya membaca.
 */
class AksesPanelGuruPetugasPersuratan implements AksesPanelGuru
{
    public function __construct(private PetugasPersuratan $petugasPersuratan) {}

    public function bolehMembuka(User $akun): bool
    {
        return $this->petugasPersuratan->akunAdalahPetugas($akun);
    }
}
