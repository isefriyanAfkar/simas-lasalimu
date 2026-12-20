<?php

namespace App\Filament\Guru\Pages\Perpustakaan;

use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Filament\Support\TampilanRekapPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Rekap Perpustakaan bulanan di panel guru (/guru/rekap-perpustakaan),
 * untuk Petugas Perpustakaan (guru maupun tendik) dan kepala sekolah yang
 * sedang menjabat (PetugasPerpustakaan::akunPetugasAtauKepalaSekolah; bukan
 * izin Shield). Bertanda TerbukaBagiPetugasPerpustakaan karena menjaga
 * aksesnya sendiri; kepala sekolah yang bukan petugas hanya membuka
 * halaman ini, bukan halaman perpustakaan lain (yang dijaga
 * PetugasPerpustakaan::akunAdalahPetugas). Angka hanya dibaca lewat
 * RekapPerpustakaan, tanpa nama siswa.
 */
class RekapBulanan extends Page implements TerbukaBagiPetugasPerpustakaan
{
    use TampilanRekapPerpustakaan;

    protected string $view = 'filament.pages.rekap-perpustakaan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 97;

    protected static ?string $navigationLabel = 'Rekap Perpustakaan';

    protected static ?string $title = 'Rekap Perpustakaan';

    protected static ?string $slug = 'rekap-perpustakaan';

    public static function canAccess(): bool
    {
        $pengguna = Filament::auth()->user();

        return $pengguna instanceof User && app(PetugasPerpustakaan::class)->akunPetugasAtauKepalaSekolah($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }
}
