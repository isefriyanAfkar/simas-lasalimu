<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Models\User;

/**
 * Akun yang BUKAN guru aktif tetapi tetap boleh membuka panel guru (/guru),
 * tanpa membuat Foundation bergantung pada domain lain. Persuratan yang
 * mengisinya (App\Domains\Persuratan\Services\AksesPanelGuruPetugasPersuratan,
 * diikat di AppServiceProvider): PTK aktif yang menjadi Petugas
 * Persuratan. Dipakai User::canAccessPanel dan User::bisaMembukaPanel.
 *
 * Membuka panel tidak berarti boleh membuka halamannya: semua halaman,
 * resource, dan widget panel guru kecuali yang bertanda
 * App\Filament\Support\TerbukaBagiPetugasPersuratan tetap khusus guru aktif
 * (App\Filament\Support\KhususGuru).
 */
interface AksesPanelGuru
{
    /**
     * Apakah akun ini, di luar status guru aktif, boleh membuka panel guru.
     */
    public function bolehMembuka(User $akun): bool;
}
