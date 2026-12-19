<?php

namespace App\Domains\Persuratan\Policies;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Models\SuratMasuk;
use App\Domains\Persuratan\Services\PetugasPersuratan;

/**
 * Policy tulisan tangan untuk membaca pindaian surat masuk. Hak diturunkan
 * dari data lewat PetugasPersuratan (bukan izin Shield): siapa yang boleh
 * melihat register surat boleh membuka pindaiannya, yaitu petugas, kepala
 * sekolah yang menjabat, operator, dan super admin. Menulis surat masuk
 * dijaga SuratMasukService (hanya petugas), bukan policy ini.
 */
class SuratMasukPolicy
{
    public function lihatPindaian(User $pengguna, SuratMasuk $suratMasuk): bool
    {
        return app(PetugasPersuratan::class)->bolehMelihatRegister($pengguna);
    }
}
