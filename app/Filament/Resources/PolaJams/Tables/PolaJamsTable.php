<?php

namespace App\Filament\Resources\PolaJams\Tables;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Each pattern with its number of lessons, the span of its day, and whether
 * it is locked (used by a weekly version or a special period that has
 * started, so its slots no longer change). Salin makes an editable copy; Hapus removes an unused
 * pattern, one at a time (no bulk delete). Both go through PolaJamService,
 * which decides; a refusal shows as a notification.
 */
class PolaJamsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('slot')->withCount([
                'mingguan as jumlah_pemakai',
                'mingguan as jumlah_pemakai_berlaku' => fn (Builder $mingguan): Builder => $mingguan->whereDate('berlaku_mulai', '<=', app(WaktuSekolah::class)->hariIni()),
                'hariPeriode as jumlah_pemakai_periode',
                'hariPeriode as jumlah_pemakai_periode_berlaku' => fn (Builder $hari): Builder => $hari->whereHas('periodeKhusus', fn (Builder $periode): Builder => $periode->whereDate('tanggal_mulai', '<=', app(WaktuSekolah::class)->hariIni())),
            ]))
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
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (PolaJam $record): string => $record->getAttribute('jumlah_pemakai_berlaku') + $record->getAttribute('jumlah_pemakai_periode_berlaku') > 0 ? 'Terkunci' : 'Bisa diubah')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Terkunci' ? 'gray' : 'success')
                    ->tooltip(fn (string $state): ?string => $state === 'Terkunci' ? 'Dipakai jadwal yang sudah berlaku: slotnya tidak bisa diubah. Salin pola ini untuk membuat versi baru.' : null),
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
                        try {
                            $salinan = app(PolaJamService::class)->salin(self::pelaku(), $record);
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title(collect($exception->errors())->flatten()->first() ?? $exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title("Pola jam {$record->nama} disalin menjadi {$salinan->nama}")->send();
                    }),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize('delete')
                    ->visible(fn (PolaJam $record): bool => (int) $record->getAttribute('jumlah_pemakai') + (int) $record->getAttribute('jumlah_pemakai_periode') === 0)
                    ->action(function (PolaJam $record): void {
                        try {
                            app(PolaJamService::class)->hapus(self::pelaku(), $record);
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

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
