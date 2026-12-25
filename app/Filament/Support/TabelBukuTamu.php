<?php

namespace App\Filament\Support;

use App\Domains\BukuTamu\Enums\GolonganTamu;
use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\BukuTamu\Services\DaftarTamu;
use App\Domains\BukuTamu\Services\HakBukuTamu;
use App\Domains\Foundation\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Daftar tamu di panel admin (operator) dan panel guru (kepala sekolah, baca
 * saja). Barisnya dari DaftarTamu; aksi ubah golongan dan tanda sampah hanya
 * tampil bagi yang boleh mengelola dan hanya memanggil BukuTamuService.
 * Isian tamu tampil sebagai teks biasa (tanpa html()). Tanpa hapus.
 */
final class TabelBukuTamu
{
    public static function atur(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(DaftarTamu::class)->query(self::pelaku()))
            ->defaultSort('waktu', 'desc')
            ->columns([
                TextColumn::make('waktu')
                    ->label('Waktu')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('nama')
                    ->label('Nama')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('jenis')
                    ->label('Datang sebagai')
                    ->formatStateUsing(fn (Tamu $record): string => $record->jenis->label())
                    ->wrap(),
                TextColumn::make('asal_tampil')
                    ->label('Asal')
                    ->state(fn (Tamu $record): string => $record->asalTampil())
                    ->wrap(),
                TextColumn::make('keperluan')
                    ->label('Keperluan')
                    ->limit(80)
                    ->wrap(),
                TextColumn::make('jumlah_orang')
                    ->label('Orang'),
                TextColumn::make('golongan')
                    ->label('Golongan')
                    ->badge()
                    ->formatStateUsing(fn (Tamu $record): string => $record->golongan->label()),
                TextColumn::make('tanda')
                    ->label('Tanda')
                    ->badge()
                    ->color('danger')
                    ->state(fn (Tamu $record): ?string => $record->adalahSampah() ? 'Sampah' : null),
            ])
            ->filters([
                Filter::make('tanggal')
                    ->schema([
                        DatePicker::make('dari')->label('Dari tanggal'),
                        DatePicker::make('sampai')->label('Sampai tanggal'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['dari'] ?? null, fn (Builder $q, string $dari): Builder => $q->whereDate('tanggal', '>=', $dari))
                        ->when($data['sampai'] ?? null, fn (Builder $q, string $sampai): Builder => $q->whereDate('tanggal', '<=', $sampai))),
                SelectFilter::make('golongan')
                    ->label('Golongan')
                    ->options(GolonganTamu::pilihan()),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Lihat')
                    ->modalHeading('Isian tamu')
                    ->schema([
                        TextEntry::make('nama')->label('Nama'),
                        TextEntry::make('asal_tampil')->label('Asal')->state(fn (Tamu $record): string => $record->asalTampil()),
                        TextEntry::make('keperluan')->label('Keperluan'),
                        TextEntry::make('jumlah_orang')->label('Jumlah orang'),
                        TextEntry::make('nama_anggota')->label('Anggota rombongan')->placeholder('-'),
                        TextEntry::make('nomor_hp')->label('Nomor HP')->placeholder('-'),
                        TextEntry::make('saran')->label('Saran')->placeholder('-'),
                    ]),
                Action::make('ubahGolongan')
                    ->label('Ubah golongan')
                    ->visible(fn (): bool => self::bolehMengelola())
                    ->fillForm(fn (Tamu $record): array => ['golongan' => $record->golongan->value])
                    ->schema([
                        Select::make('golongan')
                            ->label('Golongan')
                            ->options(GolonganTamu::pilihan())
                            ->required(),
                    ])
                    ->action(function (Tamu $record, array $data, Action $action): void {
                        try {
                            app(BukuTamuService::class)->ubahGolongan(self::pelaku(), $record, (string) $data['golongan']);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        }

                        Notification::make()->success()->title('Golongan diubah')->send();
                    }),
                Action::make('tandaiSampah')
                    ->label('Tandai sampah')
                    ->color('danger')
                    ->visible(fn (Tamu $record): bool => self::bolehMengelola() && ! $record->adalahSampah())
                    ->requiresConfirmation()
                    ->modalDescription('Isian ini tidak dihitung di rekap. Tanda bisa dibatalkan.')
                    ->action(function (Tamu $record): void {
                        app(BukuTamuService::class)->tandaiSampah(self::pelaku(), $record);
                        Notification::make()->success()->title('Ditandai sampah')->send();
                    }),
                Action::make('batalSampah')
                    ->label('Batalkan tanda sampah')
                    ->visible(fn (Tamu $record): bool => self::bolehMengelola() && $record->adalahSampah())
                    ->action(function (Tamu $record): void {
                        app(BukuTamuService::class)->batalTandaSampah(self::pelaku(), $record);
                        Notification::make()->success()->title('Tanda sampah dibatalkan')->send();
                    }),
            ])
            ->emptyStateHeading('Belum ada tamu');
    }

    private static function bolehMengelola(): bool
    {
        return app(HakBukuTamu::class)->bolehMengelola(self::pelaku());
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
