<?php

namespace App\Filament\Resources\PeriodeKhususes\Tables;

use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PeriodeKhususService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Each period with its dates, marked Terjadwal (not started), Berjalan or
 * Selesai. Hapus removes a period that has not started, one at a time (no
 * bulk delete), through PeriodeKhususService, which decides; a refusal
 * shows as a notification.
 */
class PeriodeKhususesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('tanggal_mulai', 'desc')
            ->columns([
                TextColumn::make('nama')
                    ->label('Nama')
                    ->searchable(),
                TextColumn::make('rentang')
                    ->label('Tanggal')
                    ->state(fn (PeriodeKhusus $record): string => $record->tanggal_mulai->translatedFormat('j M Y').' – '.$record->tanggal_selesai->translatedFormat('j M Y')),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (PeriodeKhusus $record): string => self::status($record))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Berjalan' => 'success',
                        'Terjadwal' => 'info',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize('delete')
                    ->visible(fn (PeriodeKhusus $record): bool => ! app(PeriodeKhususService::class)->sudahMulai($record))
                    ->action(function (PeriodeKhusus $record): void {
                        try {
                            app(PeriodeKhususService::class)->hapus(self::pelaku(), $record);
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title("Periode khusus {$record->nama} dihapus")->send();
                    }),
            ]);
    }

    private static function status(PeriodeKhusus $periode): string
    {
        $hariIni = app(WaktuSekolah::class)->hariIni();

        return match (true) {
            $periode->tanggal_selesai->toDateString() < $hariIni => 'Selesai',
            $periode->tanggal_mulai->toDateString() <= $hariIni => 'Berjalan',
            default => 'Terjadwal',
        };
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
