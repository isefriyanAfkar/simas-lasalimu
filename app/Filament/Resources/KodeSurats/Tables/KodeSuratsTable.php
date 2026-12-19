<?php

namespace App\Filament\Resources\KodeSurats\Tables;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Services\KodeSuratService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

/**
 * Semua aksi hanya memanggil KodeSuratService. Tidak ada aksi massal.
 */
class KodeSuratsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('kode')
            ->columns([
                TextColumn::make('kode')
                    ->label('Kode')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('nama')
                    ->label('Nama klasifikasi')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('aktif')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aktif' : 'Tidak aktif')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                TernaryFilter::make('aktif')
                    ->label('Status')
                    ->placeholder('Semua')
                    ->trueLabel('Aktif')
                    ->falseLabel('Tidak aktif'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('nonaktifkan')
                    ->label('Nonaktifkan')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('Kode tidak dihapus dan bisa diaktifkan lagi. Kode yang tidak aktif tidak bisa dipilih untuk surat baru.')
                    ->visible(fn (KodeSurat $record): bool => $record->aktif)
                    ->authorize('update')
                    ->action(function (KodeSurat $record): void {
                        app(KodeSuratService::class)->nonaktifkan(self::pelaku(), $record);

                        Notification::make()->success()->title("Kode surat {$record->kode} dinonaktifkan")->send();
                    }),
                Action::make('aktifkan')
                    ->label('Aktifkan')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->hidden(fn (KodeSurat $record): bool => $record->aktif)
                    ->authorize('update')
                    ->action(function (KodeSurat $record): void {
                        app(KodeSuratService::class)->aktifkan(self::pelaku(), $record);

                        Notification::make()->success()->title("Kode surat {$record->kode} diaktifkan")->send();
                    }),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Kode dihapus permanen. Kode yang sudah dipakai surat tidak bisa dihapus; nonaktifkan saja.')
                    ->authorize('delete')
                    ->action(function (KodeSurat $record): void {
                        try {
                            app(KodeSuratService::class)->hapus(self::pelaku(), $record);
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title('Kode surat tidak bisa dihapus')->body(collect($exception->errors())->flatten()->implode(' '))->send();

                            return;
                        }

                        Notification::make()->success()->title("Kode surat {$record->kode} dihapus")->send();
                    }),
            ]);
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
