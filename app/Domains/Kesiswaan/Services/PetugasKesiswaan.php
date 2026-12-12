<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;

/**
 * Satu-satunya sumber hak E-POIN: siapa guru BK, Pembina Kesiswaan, kepala
 * sekolah, dan siapa yang boleh melihat bab rahasia. BK dan Pembina
 * Kesiswaan tidak memakai peran Spatie; hak diturunkan dari data:
 * - guru BK dibaca dari Academic (PenugasanGuru::adalahGuruBk, penugasan
 *   semester aktif dengan mapel berlayanan BK);
 * - Pembina Kesiswaan dari PengaturanSekolah::pembina_kesiswaan_ptk_id,
 *   selama PTK-nya masih guru aktif;
 * - kepala sekolah dari PengaturanSekolah::kepala_sekolah_ptk_id.
 * Hanya membaca.
 */
class PetugasKesiswaan
{
    public function __construct(
        private PenugasanGuru $penugasanGuru,
        private PengaturanSekolah $pengaturanSekolah,
    ) {}

    /**
     * Apakah PTK itu guru BK semester aktif.
     */
    public function adalahBk(Ptk $ptk): bool
    {
        return $this->penugasanGuru->adalahGuruBk($ptk);
    }

    /**
     * Apakah PTK itu Pembina Kesiswaan: dipilih di Pengaturan Sekolah dan
     * masih guru berstatus aktif.
     */
    public function adalahPembina(Ptk $ptk): bool
    {
        return $this->pengaturanSekolah->pembina_kesiswaan_ptk_id === (int) $ptk->getKey() && $ptk->adalahGuruAktif();
    }

    /**
     * Apakah PTK itu kepala sekolah yang dipilih di Pengaturan Sekolah.
     */
    public function adalahKepalaSekolah(Ptk $ptk): bool
    {
        return $this->pengaturanSekolah->kepala_sekolah_ptk_id === (int) $ptk->getKey();
    }

    /**
     * Boleh melihat bab rahasia: guru BK atau kepala sekolah. Pembina
     * Kesiswaan tidak.
     */
    public function bolehMelihatRahasia(Ptk $ptk): bool
    {
        return $this->adalahBk($ptk) || $this->adalahKepalaSekolah($ptk);
    }

    /**
     * Apakah akun ini guru BK semester aktif, lewat PTK-nya. Akun tanpa PTK
     * bukan BK.
     */
    public function akunAdalahBk(User $akun): bool
    {
        $ptk = $akun->ptk;

        return $ptk !== null && $this->adalahBk($ptk);
    }

    /**
     * Apakah akun ini boleh mencatat pelanggaran dari panel guru: guru BK
     * atau Pembina Kesiswaan.
     */
    public function bolehMencatatPelanggaran(User $akun): bool
    {
        $ptk = $akun->ptk;

        return $ptk !== null && ($this->adalahBk($ptk) || $this->adalahPembina($ptk));
    }

    /**
     * Apakah semester aktif punya setidaknya satu guru BK.
     */
    public function adaGuruBk(): bool
    {
        return $this->penugasanGuru->guruBkSemesterAktif()->isNotEmpty();
    }
}
