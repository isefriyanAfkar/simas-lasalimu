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
 * Selesai. Hapus shows only when PeriodeKhususService::bolehDihapus allows
 * it (not started, and today not changed under way) and removes one period
 * at a time (no bulk delete); the service decides, and a refusal shows as
 * a notification.
 */
class PeriodeKhususesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('tanggal_mulai', 'desc')
            ->emptyStateHeading('Belum ada periode khusus')
            ->emptyStateDescription('Buat periode untuk Ramadan atau minggu ujian.')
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
                    ->modalDescription(fn (PeriodeKhusus $record): string => "Periode {$record->nama} dihapus; jadwal mingguan berlaku seperti biasa.")
                    ->authorize('delete')
                    ->visible(fn (PeriodeKhusus $record): bool => app(PeriodeKhususService::class)->bolehDihapus($record))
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

    /**
     * Terjadwal while the period has not started (PeriodeKhususService::
     * sudahMulai, the same "started" the service decides by), Selesai once
     * its last day is behind today, else Berjalan.
     */
    private static function status(PeriodeKhusus $periode): string
    {
        return match (true) {
            ! app(PeriodeKhususService::class)->sudahMulai($periode) => 'Terjadwal',
            $periode->tanggal_selesai->toDateString() < app(WaktuSekolah::class)->hariIni() => 'Selesai',
            default => 'Berjalan',
        };
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
