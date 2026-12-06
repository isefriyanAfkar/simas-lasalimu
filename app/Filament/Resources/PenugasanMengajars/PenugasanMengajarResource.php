<?php

namespace App\Filament\Resources\PenugasanMengajars;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Filament\Resources\PenugasanMengajars\Pages\CreatePenugasanMengajar;
use App\Filament\Resources\PenugasanMengajars\Pages\ListPenugasanMengajars;
use App\Filament\Resources\PenugasanMengajars\Schemas\PenugasanMengajarForm;
use App\Filament\Resources\PenugasanMengajars\Tables\PenugasanMengajarsTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Excluded from Shield in config/filament-shield.php; access is decided by
 * the hand-written PenugasanMengajarPolicy. There is no edit page: the JP
 * is changed, an assignment ended or deleted from the list, through
 * PenugasanMengajarService.
 */
class PenugasanMengajarResource extends Resource
{
    protected static ?string $model = PenugasanMengajar::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static string|UnitEnum|null $navigationGroup = 'Kurikulum';

    protected static ?int $navigationSort = 30;

    protected static ?string $modelLabel = 'penugasan mengajar';

    protected static ?string $pluralModelLabel = 'penugasan mengajar';

    protected static ?string $navigationLabel = 'Penugasan Mengajar';

    protected static ?string $slug = 'penugasan-mengajar';

    public static function form(Schema $schema): Schema
    {
        return PenugasanMengajarForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PenugasanMengajarsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPenugasanMengajars::route('/'),
            'create' => CreatePenugasanMengajar::route('/create'),
        ];
    }
}
