<?php

namespace App\Filament\Resources\PresensiHarians;

use App\Domains\Attendance\Models\PresensiHarian;
use App\Filament\Resources\PresensiHarians\Pages\ListPresensiHarians;
use App\Filament\Resources\PresensiHarians\Tables\PresensiHariansTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The daily attendance records: one list page with a manual entry (header
 * action) and a correction (row action), both through
 * PresensiGerbangService. No create or edit page and no delete. Excluded
 * from Shield in config/filament-shield.php; access is decided by the
 * hand-written PresensiHarianPolicy (operator and Petugas Presensi).
 */
class PresensiHarianResource extends Resource
{
    protected static ?string $model = PresensiHarian::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 20;

    protected static ?string $modelLabel = 'presensi harian';

    protected static ?string $pluralModelLabel = 'presensi harian';

    protected static ?string $navigationLabel = 'Presensi Harian';

    protected static ?string $slug = 'presensi-harian';

    public static function table(Table $table): Table
    {
        return PresensiHariansTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPresensiHarians::route('/'),
        ];
    }
}
