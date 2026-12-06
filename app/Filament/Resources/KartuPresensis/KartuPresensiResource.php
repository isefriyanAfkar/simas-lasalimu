<?php

namespace App\Filament\Resources\KartuPresensis;

use App\Domains\Attendance\Models\KartuPresensi;
use App\Filament\Resources\KartuPresensis\Pages\ListKartuPresensis;
use App\Filament\Resources\KartuPresensis\Tables\KartuPresensisTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Attendance cards: one list page whose actions add an RFID card, make a QR
 * card, show a QR card's image, deactivate and replace a card, all through
 * KartuPresensiService. There is no create or edit page and no delete.
 * Excluded from Shield in config/filament-shield.php; access is decided by
 * the hand-written KartuPresensiPolicy (operator and Petugas Presensi).
 */
class KartuPresensiResource extends Resource
{
    protected static ?string $model = KartuPresensi::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 50;

    protected static ?string $modelLabel = 'kartu presensi';

    protected static ?string $pluralModelLabel = 'kartu presensi';

    protected static ?string $navigationLabel = 'Kartu Presensi';

    protected static ?string $slug = 'kartu-presensi';

    public static function table(Table $table): Table
    {
        return KartuPresensisTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListKartuPresensis::route('/'),
        ];
    }
}
