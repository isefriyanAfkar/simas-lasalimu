<?php

namespace App\Domains\Foundation\Services;

/**
 * Guru (bukan tendik) berstatus aktif yang boleh dipilih menjadi kepala
 * sekolah di Pengaturan Sekolah (pilihan, guruAktif). Kepala sekolah yang
 * sudah tersimpan dibaca dengan syarat PTK aktif, guru atau tendik (aktif),
 * tanpa membuat Foundation bergantung pada People (People sudah memakai
 * Foundation). People yang mengisinya
 * (App\Domains\People\Services\KepalaSekolahDariPtk, diikat di
 * AppServiceProvider). Sementara sampai ada riwayat jabatan di langkah
 * verifikasi dokumen.
 */
interface CalonKepalaSekolah
{
    /**
     * Guru berstatus aktif, urut nama.
     *
     * @return array<int, string> id PTK => nama lengkap bergelar
     */
    public function pilihan(): array;

    /**
     * Apakah PTK $ptkId ada dan berstatus aktif, guru maupun tendik. Syarat
     * untuk membaca kepala sekolah yang sudah tersimpan (cetak dokumen).
     */
    public function aktif(int $ptkId): bool;

    /**
     * Apakah PTK $ptkId ada dan guru (bukan tendik) berstatus aktif. Syarat
     * untuk memilih kepala sekolah yang baru.
     */
    public function guruAktif(int $ptkId): bool;

    /**
     * Nama lengkap bergelar PTK $ptkId, aktif atau tidak; null kalau tidak
     * ada.
     */
    public function namaLengkap(int $ptkId): ?string;
}
