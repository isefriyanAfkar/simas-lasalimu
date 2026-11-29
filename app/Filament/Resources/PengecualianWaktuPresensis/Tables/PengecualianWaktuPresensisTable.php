<?php

namespace App\Filament\Resources\PengecualianWaktuPresensis\Tables;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PengecualianWaktuPresensiService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Newest first. No bulk actions.
 */
class PengecualianWaktuPresensisTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tanggal')->orderBy('kelompok'))
            ->columns([
                TextColumn::make('tanggal')
                    ->label('Tanggal')
                    ->date('l, j M Y'),
                TextColumn::make('kelompok')
                    ->label('Kelompok')
                    ->formatStateUsing(fn (PengecualianWaktuPresensi $record): string => $record->kelompok->label()),
                TextColumn::make('jam')
                    ->label('Masuk')
                    ->state(fn (PengecualianWaktuPresensi $record): string => substr($record->mulai_masuk, 0, 5).'–'.substr($record->batas_masuk, 0, 5)),
                TextColumn::make('pulang')
                    ->label('Pulang')
                    ->state(fn (PengecualianWaktuPresensi $record): string => substr($record->mulai_pulang, 0, 5).'–'.substr($record->batas_pulang, 0, 5)),
                TextColumn::make('keterangan')
                    ->label('Keterangan')
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('kelompok')
                    ->label('Kelompok')
                    ->options(KelompokPresensi::options()),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize('delete')
                    ->action(function (PengecualianWaktuPresensi $record): void {
                        try {
                            app(PengecualianWaktuPresensiService::class)->hapus($record);
                        } catch (PelanggaranAturanPresensi $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Pengecualian jam dihapus')->send();
                    }),
            ]);
    }
}
