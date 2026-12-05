<?php

namespace App\Filament\Resources\PolaJams\Schemas;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Services\PolaJamService;
use App\Filament\Support\GalatValidasi;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Field rules here are only for convenience; PolaJamService decides. The
 * slots are a plain repeater (no relationship): the service stores them in
 * order of their start, so the items are not reordered by hand, and the
 * lesson number (jam ke-) is counted, never typed.
 */
class PolaJamForm
{
    /**
     * A refusal from PolaJamService as the form shows it: a slot's error
     * goes to that slot (the service counts the slots in order, the form
     * keys them by uuid: $kunciSlot is the form's keys, in order), and a
     * short notification names the first slot error, so it is seen even
     * when that slot is off screen.
     *
     * @param  list<int|string>  $kunciSlot
     */
    public static function galatDariService(ValidationException $exception, array $kunciSlot): ValidationException
    {
        $galatSlot = collect($exception->errors())
            ->filter(fn (array $pesan, string $field): bool => $field === 'slot' || str_starts_with($field, 'slot.'))
            ->flatten();

        if ($galatSlot->isNotEmpty()) {
            Notification::make()
                ->danger()
                ->title('Pola jam belum disimpan')
                ->body((string) $galatSlot->first())
                ->send();
        }

        return GalatValidasi::prefix(GalatValidasi::untukRepeater($exception, 'slot', $kunciSlot), 'data');
    }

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
