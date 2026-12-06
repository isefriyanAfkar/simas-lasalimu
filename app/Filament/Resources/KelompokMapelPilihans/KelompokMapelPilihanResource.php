<?php

namespace App\Filament\Resources\KelompokMapelPilihans;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Filament\Resources\KelompokMapelPilihans\Pages\CreateKelompokMapelPilihan;
use App\Filament\Resources\KelompokMapelPilihans\Pages\EditKelompokMapelPilihan;
use App\Filament\Resources\KelompokMapelPilihans\Pages\ListKelompokMapelPilihans;
use App\Filament\Resources\KelompokMapelPilihans\RelationManagers\AnggotaKelompokRelationManager;
use App\Filament\Resources\KelompokMapelPilihans\Schemas\KelompokMapelPilihanForm;
use App\Filament\Resources\KelompokMapelPilihans\Tables\KelompokMapelPilihansTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Excluded from Shield in config/filament-shield.php; access is decided by
 * the hand-written KelompokMapelPilihanPolicy. The members are managed on a
 * group's page (AnggotaKelompokRelationManager).
 */
class KelompokMapelPilihanResource extends Resource
{
    protected static ?string $model = KelompokMapelPilihan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Kurikulum';

    protected static ?int $navigationSort = 40;

    protected static ?string $modelLabel = 'kelompok mapel pilihan';

    protected static ?string $pluralModelLabel = 'kelompok mapel pilihan';

    protected static ?string $navigationLabel = 'Kelompok Mapel Pilihan';

    protected static ?string $slug = 'kelompok-mapel-pilihan';

    public static function form(Schema $schema): Schema
    {
        return KelompokMapelPilihanForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return KelompokMapelPilihansTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            AnggotaKelompokRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListKelompokMapelPilihans::route('/'),
            'create' => CreateKelompokMapelPilihan::route('/create'),
            'edit' => EditKelompokMapelPilihan::route('/{record}/edit'),
        ];
    }
}
