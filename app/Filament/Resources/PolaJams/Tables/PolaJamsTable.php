<?php

namespace App\Filament\Resources\PolaJams\Tables;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Each pattern with its number of lessons and the span of its day. Salin
 * makes an editable copy; Hapus removes a pattern one at a time (no bulk
 * delete). Both go through PolaJamService.
 */
class PolaJamsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('slot'))
            ->defaultSort('nama')
            ->columns([
                TextColumn::make('nama')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('jumlah_jam_pelajaran')
                    ->label('Jam pelajaran')
                    ->state(fn (PolaJam $record): string => $record->slot->where('jenis', JenisSlotJam::Pelajaran)->count().' jam pelajaran'),
                TextColumn::make('rentang')
                    ->label('Rentang')
                    ->state(fn (PolaJam $record): ?string => self::rentang($record))
                    ->placeholder('—'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('salin')
                    ->label('Salin')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->requiresConfirmation()
                    ->modalDescription('Salinan bisa diubah tanpa mengubah pola aslinya.')
                    ->authorize('create')
                    ->action(function (PolaJam $record): void {
                        $salinan = app(PolaJamService::class)->salin(self::pelaku(), $record);

                        Notification::make()->success()->title("Pola jam {$record->nama} disalin menjadi {$salinan->nama}")->send();
                    }),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize('delete')
                    ->action(function (PolaJam $record): void {
                        app(PolaJamService::class)->hapus(self::pelaku(), $record);

                        Notification::make()->success()->title("Pola jam {$record->nama} dihapus")->send();
                    }),
            ]);
    }

    /**
     * "06.45–12.00": from the first start to the last end.
     */
    private static function rentang(PolaJam $polaJam): ?string
    {
        $pertama = $polaJam->slot->first();
        $terakhir = $polaJam->slot->sortBy('selesai')->last();

        if ($pertama === null || $terakhir === null) {
            return null;
        }

        return str_replace(':', '.', substr($pertama->mulai, 0, 5)).'–'.str_replace(':', '.', substr($terakhir->selesai, 0, 5));
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
