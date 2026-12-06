<?php

namespace App\Filament\Resources\PengecualianWaktuPresensis;

use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Filament\Resources\PengecualianWaktuPresensis\Pages\CreatePengecualianWaktuPresensi;
use App\Filament\Resources\PengecualianWaktuPresensis\Pages\EditPengecualianWaktuPresensi;
use App\Filament\Resources\PengecualianWaktuPresensis\Pages\ListPengecualianWaktuPresensis;
use App\Filament\Resources\PengecualianWaktuPresensis\Schemas\PengecualianWaktuPresensiForm;
use App\Filament\Resources\PengecualianWaktuPresensis\Tables\PengecualianWaktuPresensisTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Excluded from Shield in config/filament-shield.php; access is decided by
 * the hand-written PengecualianWaktuPresensiPolicy.
 */
class PengecualianWaktuPresensiResource extends Resource
{
    protected static ?string $model = PengecualianWaktuPresensi::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 70;

    protected static ?string $modelLabel = 'pengecualian jam';

    protected static ?string $pluralModelLabel = 'pengecualian jam';

    protected static ?string $navigationLabel = 'Pengecualian Jam';

    protected static ?string $slug = 'pengecualian-jam-presensi';

    public static function form(Schema $schema): Schema
    {
        return PengecualianWaktuPresensiForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PengecualianWaktuPresensisTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPengecualianWaktuPresensis::route('/'),
            'create' => CreatePengecualianWaktuPresensi::route('/create'),
            'edit' => EditPengecualianWaktuPresensi::route('/{record}/edit'),
        ];
    }
}
