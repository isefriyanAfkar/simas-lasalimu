<?php

namespace App\Filament\Resources\PolaJams\Schemas;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Services\PolaJamService;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Schema;

/**
 * Field rules here are only for convenience; PolaJamService decides. The
 * slots are a plain repeater (no relationship): the service stores them in
 * order of their start, so the items are not reordered by hand, and the
 * lesson number (jam ke-) is counted, never typed.
 */
class PolaJamForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('nama')
                    ->label('Nama')
                    ->placeholder('Senin')
                    ->required()
                    ->maxLength(50),
                Repeater::make('slot')
                    ->label('Slot')
                    ->helperText('Urutan slot mengikuti jam mulai. Jam ke- dihitung dari slot berjenis Pelajaran.')
                    ->schema([
                        Select::make('jenis')
                            ->label('Jenis')
                            ->options(JenisSlotJam::options())
                            ->default(JenisSlotJam::Pelajaran->value)
                            ->selectablePlaceholder(false)
                            ->required(),
                        TimePicker::make('mulai')
                            ->label('Mulai')
                            ->seconds(false)
                            ->required(),
                        TimePicker::make('selesai')
                            ->label('Selesai')
                            ->seconds(false)
                            ->required(),
                    ])
                    ->columns(3)
                    ->reorderable(false)
                    ->defaultItems(1)
                    ->maxItems(PolaJamService::SLOT_MAKS)
                    ->addActionLabel('Tambah slot')
                    ->columnSpanFull(),
            ]);
    }
}
