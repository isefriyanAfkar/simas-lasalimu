<?php

namespace App\Filament\Resources\HariLiburs\Schemas;

use App\Domains\Attendance\Enums\KelompokPresensi;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

/**
 * Field rules here are only for convenience; HariLiburService decides.
 */
class HariLiburForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('nama')
                    ->label('Nama')
                    ->placeholder('Libur Semester Ganjil')
                    ->required()
                    ->maxLength(100),
                Select::make('kelompok')
                    ->label('Berlaku untuk')
                    ->options(KelompokPresensi::options())
                    ->placeholder('Siswa dan guru/staf'),
                DatePicker::make('tanggal_mulai')
                    ->label('Tanggal mulai')
                    ->required(),
                DatePicker::make('tanggal_selesai')
                    ->label('Tanggal selesai')
                    ->helperText('Kosongkan untuk libur satu hari.'),
            ]);
    }
}
