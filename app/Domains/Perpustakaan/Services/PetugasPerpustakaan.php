<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu-satunya sumber hak Perpustakaan. Petugas Perpustakaan tidak memakai
 * peran Spatie; hak diturunkan dari data (P-1):
 * - petugas: PTK (guru atau tendik) yang idnya ada di
 *   PengaturanPerpustakaan::petugas_ptk_ids dan masih berstatus aktif;
 *   akunnya juga harus aktif.
 * Hanya membaca. Pengaturan dibaca segar dari container setiap kali.
 */
class PetugasPerpustakaan
{
    /**
     * Apakah PTK itu Petugas Perpustakaan: dipilih di Pengaturan
     * Perpustakaan dan masih berstatus aktif.
     */
    public function adalahPetugas(Ptk $ptk): bool
    {
        return $ptk->status === StatusPtk::Aktif
            && in_array((int) $ptk->getKey(), $this->idPetugas(), true);
    }

    /**
     * Apakah akun ini Petugas Perpustakaan, lewat PTK-nya: akun aktif dan PTK
     * petugas. Akun tanpa PTK bukan petugas.
     */
    public function akunAdalahPetugas(User $akun): bool
    {
        $ptk = $akun->ptk;

        return $akun->status_aktif && $ptk !== null && $this->adalahPetugas($ptk);
    }

    /**
     * Apakah sudah ada setidaknya satu Petugas Perpustakaan yang aktif: PTK
     * berstatus aktif dengan akun yang aktif juga (sama dengan
     * akunAdalahPetugas), supaya peringatan "belum ada petugas" tetap muncul
     * bila satu-satunya petugas akunnya nonaktif.
     */
    public function adaPetugas(): bool
    {
        return Ptk::query()
            ->whereKey($this->idPetugas())
            ->where('status', StatusPtk::Aktif->value)
            ->whereHas('user', fn (Builder $akun) => $akun->where('status_aktif', true))
            ->exists();
    }

    /**
     * @return list<int>
     */
    private function idPetugas(): array
    {
        return app(PengaturanPerpustakaan::class)->petugas_ptk_ids;
    }
}
