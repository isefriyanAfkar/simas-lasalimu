<?php

namespace App\Filament\Resources\KodeSurats;

use App\Domains\Persuratan\Models\KodeSurat;
use App\Filament\Resources\KodeSurats\Pages\CreateKodeSurat;
use App\Filament\Resources\KodeSurats\Pages\EditKodeSurat;
use App\Filament\Resources\KodeSurats\Pages\ListKodeSurats;
use App\Filament\Resources\KodeSurats\Schemas\KodeSuratForm;
use App\Filament\Resources\KodeSurats\Tables\KodeSuratsTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Dikecualikan dari Shield di config/filament-shield.php; akses ditentukan
 * KodeSuratPolicy tulisan tangan (operator dan super admin). Semua penulisan
 * lewat KodeSuratService.
 */
class KodeSuratResource extends Resource
{
    protected static ?string $model = KodeSurat::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'Persuratan';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'kode';

    protected static ?string $modelLabel = 'kode surat';

    protected static ?string $pluralModelLabel = 'kode surat';

    protected static ?string $navigationLabel = 'Daftar Kode Surat';

    protected static ?string $slug = 'kode-surat';

    public static function form(Schema $schema): Schema
    {
        return KodeSuratForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return KodeSuratsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListKodeSurats::route('/'),
            'create' => CreateKodeSurat::route('/create'),
            'edit' => EditKodeSurat::route('/{record}/edit'),
        ];
    }
}
