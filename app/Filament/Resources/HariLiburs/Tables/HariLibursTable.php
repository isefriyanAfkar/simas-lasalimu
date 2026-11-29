<?php

namespace App\Filament\Resources\HariLiburs\Tables;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Services\HariLiburService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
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
class HariLibursTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tanggal_mulai')->orderByDesc('id'))
            ->columns([
                TextColumn::make('nama')
                    ->label('Nama')
                    ->searchable(),
                TextColumn::make('tanggal_mulai')
                    ->label('Mulai')
                    ->date('j M Y'),
                TextColumn::make('tanggal_selesai')
                    ->label('Selesai')
                    ->date('j M Y'),
                TextColumn::make('kelompok')
                    ->label('Berlaku untuk')
                    ->formatStateUsing(fn (HariLibur $record): string => $record->kelompok?->label() ?? 'Semua')
                    ->placeholder('Siswa dan guru/staf'),
            ])
            ->filters([
                SelectFilter::make('kelompok')
                    ->label('Berlaku untuk')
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
                    ->action(function (HariLibur $record): void {
                        try {
                            app(HariLiburService::class)->hapus($record);
                        } catch (PelanggaranAturanPresensi $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title("Hari libur {$record->nama} dihapus")->send();
                    }),
            ]);
    }
}
