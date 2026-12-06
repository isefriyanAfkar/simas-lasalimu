<?php

namespace App\Filament\Resources\PeriodeKhususes;

use App\Domains\Academic\Models\PeriodeKhusus;
use App\Filament\Resources\PeriodeKhususes\Pages\CreatePeriodeKhusus;
use App\Filament\Resources\PeriodeKhususes\Pages\EditPeriodeKhusus;
use App\Filament\Resources\PeriodeKhususes\Pages\ListPeriodeKhususes;
use App\Filament\Resources\PeriodeKhususes\Schemas\PeriodeKhususForm;
use App\Filament\Resources\PeriodeKhususes\Tables\PeriodeKhususesTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Special periods of the lesson schedule (Ramadan and the like). Excluded
 * from Shield in config/filament-shield.php; access is decided by the
 * hand-written PeriodeKhususPolicy. Every write goes through
 * PeriodeKhususService.
 */
class PeriodeKhususResource extends Resource
{
    protected static ?string $model = PeriodeKhusus::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Jadwal';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'nama';

    protected static ?string $modelLabel = 'periode khusus';

    protected static ?string $pluralModelLabel = 'periode khusus';

    protected static ?string $navigationLabel = 'Periode Khusus';

    protected static ?string $slug = 'periode-khusus';

    public static function form(Schema $schema): Schema
    {
        return PeriodeKhususForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PeriodeKhususesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPeriodeKhususes::route('/'),
            'create' => CreatePeriodeKhusus::route('/create'),
            'edit' => EditPeriodeKhusus::route('/{record}/edit'),
        ];
    }
}
