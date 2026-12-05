<?php

namespace App\Filament\Resources\PolaJams\Tables;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PolaJams\PolaJamResource;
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
 * Setiap pola dengan jumlah jam pelajarannya, rentang harinya, dan apakah
 * pola itu terkunci (dipakai jadwal mingguan atau periode khusus yang sudah
 * mulai, sehingga susunan jamnya tidak berubah lagi; PolaJamService::terkunci
 * yang menentukan). Salin membuat salinan yang bisa diubah; Hapus menghapus
 * pola yang tidak dipakai, satu per satu (tanpa hapus massal), dan hanya
 * tampil untuk pola seperti itu (PolaJamService::dipakai). Keduanya lewat
 * PolaJamService, yang memutuskan; penolakan tampil sebagai notifikasi.
 */
class PolaJamsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('slot'))
            ->defaultSort('nama')
            ->emptyStateHeading('Belum ada pola jam')
            ->emptyStateDescription('Buat pola pertama, misalnya Senin, lalu atur jadwalnya di Jadwal Jam Pelajaran.')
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
                    ->state(fn (PolaJam $record): string => app(PolaJamService::class)->terkunci($record) ? 'Terkunci' : 'Bisa diubah')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Terkunci' ? 'gray' : 'success')
                    ->tooltip(fn (string $state): ?string => $state === 'Terkunci' ? 'Dipakai jadwal yang sudah berlaku: susunan jamnya tidak bisa diubah. Salin pola ini untuk membuat versi baru.' : null),
            ])
            ->recordActions([
                EditAction::make(),
                self::aksiSalin(),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(fn (PolaJam $record): string => "Pola jam {$record->nama} dihapus dan tidak bisa dikembalikan.")
                    ->authorize('delete')
                    ->visible(fn (PolaJam $record): bool => ! app(PolaJamService::class)->dipakai($record))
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
     * Salin lewat PolaJamService; penolakan tampil sebagai notifikasi. Di
     * daftar, salinan muncul di tabel; di keterangan pola terkunci
     * ($bukaSalinan), halaman langsung membuka salinan itu untuk diubah,
     * dan konfirmasinya memperingatkan bahwa perubahan yang belum disimpan
     * di halaman itu tidak ikut disalin (salinan dibuat dari data tersimpan).
     */
    public static function aksiSalin(bool $bukaSalinan = false): Action
    {
        return Action::make('salin')
            ->label('Salin')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->requiresConfirmation()
            ->modalDescription($bukaSalinan
                ? 'Salinan bisa diubah tanpa mengubah pola aslinya. Perubahan yang belum disimpan di halaman ini tidak ikut disalin.'
                : 'Salinan bisa diubah tanpa mengubah pola aslinya.')
            ->authorize('create')
            ->action(function (PolaJam $record, Action $action) use ($bukaSalinan): void {
                try {
                    $salinan = app(PolaJamService::class)->salin(self::pelaku(), $record);
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title(collect($exception->errors())->flatten()->first() ?? $exception->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title("Pola jam {$record->nama} disalin menjadi {$salinan->nama}")->send();

                if ($bukaSalinan) {
                    $action->redirect(PolaJamResource::getUrl('edit', ['record' => $salinan]));
                }
            });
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
