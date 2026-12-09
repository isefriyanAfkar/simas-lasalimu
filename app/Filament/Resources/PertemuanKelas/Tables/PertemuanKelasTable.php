<?php

namespace App\Filament\Resources\PertemuanKelas\Tables;

use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Filament\Support\GalatValidasi;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Jurnal hari yang sudah lewat (menurut WaktuSekolah), terbaru lebih dulu,
 * dengan saringan status (bawaannya tidak terisi). Aksi Isi alasan (jam
 * tidak terisi; piket dan operator) dan Buka kunci (jurnal apa pun;
 * operator) memanggil JurnalMengajarService. Tanpa aksi massal.
 */
class PertemuanKelasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['rombel', 'kelompokMapelPilihan', 'mataPelajaran', 'ptk.user'])
                ->where('tanggal', '<', app(WaktuSekolah::class)->hariIni()))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tanggal')->orderBy('jam_mulai_ke')->orderBy('id'))
            ->columns([
                TextColumn::make('tanggal')
                    ->label('Tanggal')
                    ->date('D, j M Y'),
                TextColumn::make('jam_mulai_ke')
                    ->label('Jam')
                    ->formatStateUsing(fn (PertemuanKelas $record): string => $record->jam()),
                TextColumn::make('kelas')
                    ->label('Kelas')
                    ->state(fn (PertemuanKelas $record): string => $record->label()),
                TextColumn::make('ptk_id')
                    ->label('Guru')
                    ->formatStateUsing(fn (PertemuanKelas $record): string => $record->ptk->nama_lengkap),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (PertemuanKelas $record): string => $record->status->label())
                    ->color(fn (PertemuanKelas $record): string => $record->status === StatusPertemuan::TidakTerisi ? 'danger' : 'gray')
                    ->description(fn (PertemuanKelas $record): ?string => $record->dibuka_sampai === null ? null : 'Dibuka sampai '.self::waktu($record)),
                TextColumn::make('alasan')
                    ->label('Alasan')
                    ->formatStateUsing(fn (PertemuanKelas $record): string => $record->alasan?->label() ?? '')
                    ->description(fn (PertemuanKelas $record): ?string => $record->keterangan_alasan),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(StatusPertemuan::options())
                    ->default(StatusPertemuan::TidakTerisi->value),
            ])
            ->recordActions([
                Action::make('isiAlasan')
                    ->label('Isi alasan')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize('isiAlasan')
                    ->visible(fn (PertemuanKelas $record): bool => $record->status === StatusPertemuan::TidakTerisi)
                    ->fillForm(fn (PertemuanKelas $record): array => ['alasan' => $record->alasan?->value, 'keterangan_alasan' => $record->keterangan_alasan])
                    ->schema([
                        Select::make('alasan')
                            ->label('Alasan')
                            ->options(AlasanTidakTerlaksana::options())
                            ->required()
                            ->live(),
                        Textarea::make('keterangan_alasan')
                            ->label('Keterangan')
                            ->visible(fn (Get $get): bool => $get('alasan') === AlasanTidakTerlaksana::Lainnya->value),
                    ])
                    ->action(function (PertemuanKelas $record, array $data, Action $action): void {
                        try {
                            app(JurnalMengajarService::class)->isiAlasan(self::pelaku(), $record, $data);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        } catch (PelanggaranAturanPresensi $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Alasan disimpan')->send();
                    }),
                Action::make('bukaKunci')
                    ->label('Buka kunci')
                    ->icon(Heroicon::OutlinedLockOpen)
                    ->color('warning')
                    ->authorize('bukaKunci')
                    ->modalDescription('Guru jam ini bisa mengubah jurnalnya lagi selama '.JurnalMengajarService::BUKA_KUNCI_JAM.' jam.')
                    ->schema([
                        Textarea::make('alasan')
                            ->label('Alasan membuka kunci'),
                    ])
                    ->action(function (PertemuanKelas $record, array $data, Action $action): void {
                        try {
                            $dibuka = app(JurnalMengajarService::class)->bukaKunci(self::pelaku(), $record, $data);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        } catch (PelanggaranAturanPresensi $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Kunci jurnal dibuka sampai '.self::waktu($dibuka))->send();
                    }),
            ]);
    }

    /**
     * "Rabu, 9 Desember 2026 pukul 09.00".
     */
    private static function waktu(PertemuanKelas $jurnal): string
    {
        return (string) $jurnal->dibuka_sampai?->locale('id')->translatedFormat('l, j F Y \p\u\k\u\l H.i');
    }

    private static function pelaku(): User
    {
        /** @var User */
        return Filament::auth()->user();
    }
}
