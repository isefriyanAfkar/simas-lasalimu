<?php

namespace App\Filament\Resources\AturanPoins;

use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Filament\Resources\AturanPoins\Pages\CreateAturanPoin;
use App\Filament\Resources\AturanPoins\Pages\EditAturanPoin;
use App\Filament\Resources\AturanPoins\Pages\ListAturanPoins;
use App\Filament\Resources\AturanPoins\Schemas\AturanPoinForm;
use App\Filament\Resources\AturanPoins\Tables\AturanPoinsTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Bobot tata tertib dan prestasi. Dikeluarkan dari Shield di
 * config/filament-shield.php; akses ditentukan AturanPoinPolicy. Butir tidak
 * pernah dihapus (dirujuk catatan poin), jadi tidak ada aksi hapus: butir
 * hanya dinonaktifkan atau diaktifkan lagi.
 */
class AturanPoinResource extends Resource
{
    protected static ?string $model = AturanPoin::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|UnitEnum|null $navigationGroup = 'Kesiswaan';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'kode';

    protected static ?string $modelLabel = 'aturan poin';

    protected static ?string $pluralModelLabel = 'aturan poin';

    protected static ?string $navigationLabel = 'Aturan Poin';

    protected static ?string $slug = 'aturan-poin';

    public static function form(Schema $schema): Schema
    {
        return AturanPoinForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AturanPoinsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAturanPoins::route('/'),
            'create' => CreateAturanPoin::route('/create'),
            'edit' => EditAturanPoin::route('/{record}/edit'),
        ];
    }
}
