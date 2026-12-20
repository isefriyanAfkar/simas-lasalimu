<?php

namespace App\Filament\Support;

use App\Domains\Foundation\Models\User;
use Filament\Facades\Filament;

/**
 * Penjaga bawaan halaman panel guru (/guru): hanya guru aktif. Panel guru
 * juga terbuka bagi Petugas Persuratan dan Petugas Perpustakaan yang bukan
 * guru (kontrak App\Domains\Foundation\Services\AksesPanelGuru), padahal
 * halaman lama menganggap penggunanya guru, jadi setiap halaman di
 * App\Filament\Guru wajib memakai trait ini (canAccess bawaannya khusus
 * guru aktif) atau bertanda TerbukaBagiPetugasPersuratan atau
 * TerbukaBagiPetugasPerpustakaan (satu penanda per modul).
 *
 * Halaman yang punya syarat sendiri mendefinisikan canAccess sendiri
 * (yang menang atas trait ini) dan WAJIB memulainya dengan
 * penggunaAdalahGuruAktif() supaya syarat guru tidak hilang, mis.
 * `return static::penggunaAdalahGuruAktif() && ...;`.
 * PenjagaBawaanPanelGuruTest menelusuri registry panel dan gagal bila ada
 * halaman yang terbuka bagi tendik petugas tanpa tanda.
 */
trait KhususGuru
{
    public static function canAccess(): bool
    {
        return static::penggunaAdalahGuruAktif();
    }

    /**
     * Apakah yang sedang masuk di panel ini guru berstatus aktif.
     */
    protected static function penggunaAdalahGuruAktif(): bool
    {
        $pengguna = Filament::auth()->user();

        return $pengguna instanceof User && $pengguna->ptk?->adalahGuruAktif() === true;
    }
}
