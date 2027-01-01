<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Foundation\Models\User;

/**
 * Policy tulisan tangan untuk permohonan izin dan sakit. Hak membuka bukti
 * diturunkan dari data (wali kelas aktif) lewat PermohonanPresensiService,
 * bukan dari izin Shield saja. Super admin lolos lewat Gate::before.
 */
class PermohonanPresensiPolicy
{
    public function lihatBukti(User $pengguna, PermohonanPresensi $permohonan): bool
    {
        return app(PermohonanPresensiService::class)->bolehMelihatBukti($pengguna, $permohonan);
    }
}
