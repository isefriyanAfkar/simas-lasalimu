<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Filament\Support\TampilanRekapBukuTamu;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Rekap Buku Tamu di panel admin (/admin/rekap-buku-tamu), untuk pemegang
 * ViewAny:BukuTamu.
 */
class LihatRekapBukuTamu extends Page
{
    use TampilanRekapBukuTamu;

    protected string $view = 'filament.pages.rekap-buku-tamu';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Buku Tamu';

    protected static ?int $navigationSort = 94;

    protected static ?string $navigationLabel = 'Rekap Buku Tamu';

    protected static ?string $title = 'Rekap Buku Tamu';

    protected static ?string $slug = 'rekap-buku-tamu';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->status_aktif && $user->can('ViewAny:BukuTamu');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }
}
