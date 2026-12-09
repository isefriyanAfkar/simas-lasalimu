<?php

namespace App\Filament\Resources\PenggantianGurus;

use App\Domains\Attendance\Models\PenggantianGuru;
use App\Filament\Resources\PenggantianGurus\Pages\CreatePenggantianGuru;
use App\Filament\Resources\PenggantianGurus\Pages\ListPenggantianGurus;
use App\Filament\Resources\PenggantianGurus\Schemas\PenggantianGuruForm;
use App\Filament\Resources\PenggantianGurus\Tables\PenggantianGurusTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Guru Pengganti: piket atau operator menunjuk guru pengganti harian untuk
 * satu blok mengajar guru yang berhalangan, dan membatalkannya selama
 * penggantinya belum mengisi jurnal. Semuanya lewat JurnalMengajarService;
 * penunjukan tidak pernah diubah. Dikecualikan dari Shield di
 * config/filament-shield.php; aksesnya diputuskan PenggantianGuruPolicy.
 */
class PenggantianGuruResource extends Resource
{
    protected static ?string $model = PenggantianGuru::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 25;

    protected static ?string $modelLabel = 'guru pengganti';

    protected static ?string $pluralModelLabel = 'guru pengganti';

    protected static ?string $navigationLabel = 'Guru Pengganti';

    protected static ?string $slug = 'guru-pengganti';

    public static function form(Schema $schema): Schema
    {
        return PenggantianGuruForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PenggantianGurusTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPenggantianGurus::route('/'),
            'create' => CreatePenggantianGuru::route('/create'),
        ];
    }
}
