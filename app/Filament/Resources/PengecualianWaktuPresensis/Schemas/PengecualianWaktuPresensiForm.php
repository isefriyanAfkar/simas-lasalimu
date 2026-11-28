<?php

namespace App\Filament\Resources\PengecualianWaktuPresensis\Schemas;

use App\Domains\Attendance\Enums\KelompokPresensi;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Schema;

/**
 * Field rules here are only for convenience; PengecualianWaktuPresensiService
 * decides.
 */
class PengecualianWaktuPresensiForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('tanggal')
                    ->label('Tanggal')
                    ->required(),
                Select::make('kelompok')
                    ->label('Kelompok')
                    ->options(KelompokPresensi::options())
                    ->required(),
                TimePicker::make('mulai_masuk')->label('Mulai masuk')->seconds(false)->required(),
                TimePicker::make('batas_masuk')->label('Batas masuk')->seconds(false)->required(),
                TimePicker::make('mulai_pulang')->label('Mulai pulang')->seconds(false)->required(),
                TimePicker::make('batas_pulang')->label('Batas pulang')->seconds(false)->required(),
                TextInput::make('keterangan')
                    ->label('Keterangan')
                    ->placeholder('Pulang cepat karena rapat guru')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
            ]);
    }
}
