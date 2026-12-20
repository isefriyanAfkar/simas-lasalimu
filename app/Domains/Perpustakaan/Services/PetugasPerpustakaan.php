<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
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
 * - hak lihat rekap bulanan (P-2): petugas, kepala sekolah yang menjabat
 *   (dibaca lewat DokumenResmiService, dengan app() saat dipakai supaya
 *   pemeriksaan petugas yang sering dipanggil tetap ringan), operator, dan
 *   super admin.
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
     * Apakah akun ini Petugas Perpustakaan atau kepala sekolah yang sedang
     * menjabat (DokumenResmiService::akunKepalaSekolah): yang boleh membuka
     * Rekap Perpustakaan di panel guru (/guru). Operator dan super admin
     * tidak termasuk di sini; mereka membukanya di panel /admin.
     */
    public function akunPetugasAtauKepalaSekolah(User $akun): bool
    {
        return $akun->status_aktif
            && ($this->akunAdalahPetugas($akun) || app(DokumenResmiService::class)->akunKepalaSekolah($akun));
    }

    /**
     * Penentu hak lihat rekap bulanan (P-2): Petugas Perpustakaan, kepala
     * sekolah yang menjabat, operator, dan super admin. Operator dan super
     * admin dikenali lewat izin View:RekapPerpustakaan (super admin lewat
     * Gate::before). Akun nonaktif tidak boleh.
     */
    public function bolehMelihatRekap(User $akun): bool
    {
        return $akun->status_aktif
            && ($this->akunPetugasAtauKepalaSekolah($akun) || $akun->can('View:RekapPerpustakaan'));
    }

    /**
     * @return list<int>
     */
    private function idPetugas(): array
    {
        return app(PengaturanPerpustakaan::class)->petugas_ptk_ids;
    }
}
