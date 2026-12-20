<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Models\User;

/**
 * Akun yang BUKAN guru aktif tetapi tetap boleh membuka panel guru (/guru),
 * tanpa membuat Foundation bergantung pada domain lain. Tiap modul yang
 * punya petugas bukan guru mengisinya dan memberinya tag "akses-panel-guru"
 * di AppServiceProvider (Persuratan: AksesPanelGuruPetugasPersuratan, PTK
 * aktif yang menjadi Petugas Persuratan; Perpustakaan:
 * AksesPanelGuruPetugasPerpustakaan). Kontrak ini sendiri diikat ke
 * AksesPanelGuruGabungan, yang benar bila salah satu pengisi benar.
 * Dipakai User::canAccessPanel dan User::bisaMembukaPanel.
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
