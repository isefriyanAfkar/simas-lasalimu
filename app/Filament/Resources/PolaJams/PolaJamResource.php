<?php

namespace App\Filament\Resources\PolaJams;

use App\Domains\Academic\Models\PolaJam;
use App\Filament\Resources\PolaJams\Pages\CreatePolaJam;
use App\Filament\Resources\PolaJams\Pages\EditPolaJam;
use App\Filament\Resources\PolaJams\Pages\ListPolaJams;
use App\Filament\Resources\PolaJams\Schemas\PolaJamForm;
use App\Filament\Resources\PolaJams\Tables\PolaJamsTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Lesson time patterns. Excluded from Shield in config/filament-shield.php;
 * access is decided by the hand-written PolaJamPolicy. Every write goes
 * through PolaJamService.
 */
class PolaJamResource extends Resource
{
    protected static ?string $model = PolaJam::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'Jadwal';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'nama';

    protected static ?string $modelLabel = 'pola jam';

    protected static ?string $pluralModelLabel = 'pola jam';

    protected static ?string $navigationLabel = 'Pola Jam';

    protected static ?string $slug = 'pola-jam';

    public static function form(Schema $schema): Schema
    {
        return PolaJamForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PolaJamsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPolaJams::route('/'),
            'create' => CreatePolaJam::route('/create'),
            'edit' => EditPolaJam::route('/{record}/edit'),
        ];
    }
}
