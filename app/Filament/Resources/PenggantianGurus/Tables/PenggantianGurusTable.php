<?php

namespace App\Filament\Resources\PenggantianGurus\Tables;

use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Foundation\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tanggal terbaru lebih dulu. Satu-satunya aksi adalah Batalkan, lewat
 * JurnalMengajarService::batalkanPengganti. Tanpa aksi massal.
 */
class PenggantianGurusTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['rombel', 'kelompokMapelPilihan', 'mataPelajaran', 'ptkAsal.user', 'ptkPengganti.user']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tanggal')->orderBy('jam_mulai_ke')->orderByDesc('id'))
            ->columns([
                TextColumn::make('tanggal')
                    ->label('Tanggal')
                    ->date('D, j M Y'),
                TextColumn::make('jam_mulai_ke')
                    ->label('Jam')
                    ->formatStateUsing(fn (PenggantianGuru $record): string => $record->jam()),
                TextColumn::make('kelas')
                    ->label('Kelas')
                    ->state(fn (PenggantianGuru $record): string => $record->label()),
                TextColumn::make('ptk_asal_id')
                    ->label('Guru berhalangan')
                    ->formatStateUsing(fn (PenggantianGuru $record): string => $record->ptkAsal->nama_lengkap),
                TextColumn::make('ptk_pengganti_id')
                    ->label('Guru pengganti')
                    ->formatStateUsing(fn (PenggantianGuru $record): string => $record->ptkPengganti->nama_lengkap),
                TextColumn::make('alasan')
                    ->label('Alasan')
                    ->formatStateUsing(fn (PenggantianGuru $record): string => $record->alasan->label())
                    ->description(fn (PenggantianGuru $record): ?string => $record->keterangan_alasan),
            ])
            ->recordActions([
                Action::make('batalkan')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Guru asal kembali mengisi jurnal jam ini.')
                    ->authorize('delete')
                    ->action(function (PenggantianGuru $record): void {
                        /** @var User $pelaku */
                        $pelaku = Filament::auth()->user();

                        try {
                            app(JurnalMengajarService::class)->batalkanPengganti($pelaku, $record);
                        } catch (PelanggaranAturanPresensi $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Penunjukan guru pengganti dibatalkan')->send();
                    }),
            ]);
    }
}
