<?php

namespace App\Domains\Persuratan\Services;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu-satunya sumber hak persuratan. Petugas Persuratan tidak memakai
 * peran Spatie; hak diturunkan dari data:
 * - petugas: PTK (guru atau tendik) yang idnya ada di
 *   PengaturanSekolah::petugas_persuratan_ptk_ids dan masih berstatus
 *   aktif; akunnya juga harus aktif;
 * - kepala sekolah: yang sedang menjabat di Pengaturan Sekolah dan masih
 *   aktif (DokumenResmiService::akunKepalaSekolah);
 * - register surat dilihat petugas, kepala sekolah, operator, dan super
 *   admin. Super admin diperlakukan sama dengan operator, seperti pada
 *   PoinSiswa. Hak melihat PDF surat keluar tidak termasuk di sini.
 * Hanya membaca. Pengaturan dibaca segar dari container setiap kali.
 */
class PetugasPersuratan
{
    public function __construct(private DokumenResmiService $dokumenResmi) {}

    /**
     * Apakah PTK itu Petugas Persuratan: dipilih di Pengaturan Sekolah dan
     * masih berstatus aktif.
     */
    public function adalahPetugas(Ptk $ptk): bool
    {
        return $ptk->status === StatusPtk::Aktif
            && in_array((int) $ptk->getKey(), $this->idPetugas(), true);
    }

    /**
     * Apakah akun ini Petugas Persuratan, lewat PTK-nya: akun aktif dan PTK
     * petugas. Akun tanpa PTK bukan petugas.
     */
    public function akunAdalahPetugas(User $akun): bool
    {
        $ptk = $akun->ptk;

        return $akun->status_aktif && $ptk !== null && $this->adalahPetugas($ptk);
    }

    /**
     * Apakah sudah ada setidaknya satu Petugas Persuratan yang aktif: PTK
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
     * Boleh melihat register surat: petugas, kepala sekolah yang menjabat,
     * operator, atau super admin. Akun nonaktif tidak.
     */
    public function bolehMelihatRegister(User $akun): bool
    {
        if (! $akun->status_aktif) {
            return false;
        }

        return $this->adalahOperatorAtauSuperAdmin($akun)
            || $this->akunAdalahPetugas($akun)
            || $this->dokumenResmi->akunKepalaSekolah($akun);
    }

    /**
     * Akun aktif berperan operator atau super admin (super admin
     * diperlakukan sama dengan operator). Dipakai register di panel admin.
     */
    public function adalahOperatorAtauSuperAdmin(User $akun): bool
    {
        return $akun->status_aktif
            && $akun->hasAnyRole([Peran::SuperAdmin->value, Peran::Operator->value]);
    }

    /**
     * @return list<int>
     */
    private function idPetugas(): array
    {
        return app(PengaturanSekolah::class)->petugas_persuratan_ptk_ids;
    }
}
