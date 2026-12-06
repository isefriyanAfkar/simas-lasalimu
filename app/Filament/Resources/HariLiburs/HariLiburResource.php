<?php

namespace App\Filament\Resources\HariLiburs;

use App\Domains\Attendance\Models\HariLibur;
use App\Filament\Resources\HariLiburs\Pages\CreateHariLibur;
use App\Filament\Resources\HariLiburs\Pages\EditHariLibur;
use App\Filament\Resources\HariLiburs\Pages\ListHariLiburs;
use App\Filament\Resources\HariLiburs\Schemas\HariLiburForm;
use App\Filament\Resources\HariLiburs\Tables\HariLibursTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Excluded from Shield in config/filament-shield.php; access is decided by
 * the hand-written HariLiburPolicy.
 */
class HariLiburResource extends Resource
{
    protected static ?string $model = HariLibur::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 60;

    protected static ?string $recordTitleAttribute = 'nama';

    protected static ?string $modelLabel = 'hari libur';

    protected static ?string $pluralModelLabel = 'hari libur';

    protected static ?string $navigationLabel = 'Hari Libur';

    protected static ?string $slug = 'hari-libur';

    public static function form(Schema $schema): Schema
    {
        return HariLiburForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return HariLibursTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListHariLiburs::route('/'),
            'create' => CreateHariLibur::route('/create'),
            'edit' => EditHariLibur::route('/{record}/edit'),
        ];
    }
}
