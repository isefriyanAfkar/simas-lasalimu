<?php

namespace App\Filament\Guru\Pages\BukuTamu;

use App\Domains\BukuTamu\Services\HakBukuTamu;
use App\Domains\Foundation\Models\User;
use App\Filament\Support\KhususGuru;
use App\Filament\Support\TampilanRekapBukuTamu;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Rekap Buku Tamu di panel guru (/guru/rekap-buku-tamu), hanya untuk kepala
 * sekolah yang sedang menjabat.
 */
class RekapTamu extends Page
{
    use KhususGuru;
    use TampilanRekapBukuTamu;

    protected string $view = 'filament.pages.rekap-buku-tamu';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 99;

    protected static ?string $navigationLabel = 'Rekap Buku Tamu';

    protected static ?string $title = 'Rekap Buku Tamu';

    protected static ?string $slug = 'rekap-buku-tamu';

    public static function canAccess(): bool
    {
        $pengguna = Filament::auth()->user();

        return static::penggunaAdalahGuruAktif() && $pengguna instanceof User && app(HakBukuTamu::class)->adalahKepalaSekolah($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }
}
