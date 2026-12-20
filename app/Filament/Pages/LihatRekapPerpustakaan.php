<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Filament\Support\TampilanRekapPerpustakaan;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Rekap Perpustakaan bulanan di panel admin (/admin/rekap-perpustakaan),
 * hanya baca, untuk yang punya izin View:RekapPerpustakaan (operator;
 * super admin lewat Gate::before). Angka dibaca lewat RekapPerpustakaan,
 * tanpa nama siswa; dikecualikan dari izin halaman Shield seperti
 * KelolaPengaturanPerpustakaan.
 */
class LihatRekapPerpustakaan extends Page
{
    use TampilanRekapPerpustakaan;

    protected string $view = 'filament.pages.rekap-perpustakaan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Perpustakaan';

    protected static ?int $navigationSort = 91;

    protected static ?string $navigationLabel = 'Rekap Perpustakaan';

    protected static ?string $title = 'Rekap Perpustakaan';

    protected static ?string $slug = 'rekap-perpustakaan';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->status_aktif && $user->can('View:RekapPerpustakaan');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }
}
