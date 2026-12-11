<?php

namespace App\Filament\Resources\PresensiHarians\Tables;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Filament\Support\GalatValidasi;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * One date at a time (today by default), filtered by group, rombel and
 * status. No bulk action, no delete.
 */
class PresensiHariansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['siswa.user', 'ptk.user', 'rombel.tahunAjaran']))
            ->defaultSort('jam_masuk')
            ->columns([
                TextColumn::make('orang')
                    ->label('Nama')
                    ->state(fn (PresensiHarian $record): string => $record->labelOrang())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $query): Builder => $query
                        ->whereHas('siswa', fn (Builder $siswa): Builder => $siswa->where('nis', 'like', "%{$search}%")->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', "%{$search}%")))
                        ->orWhereHas('ptk.user', fn (Builder $user): Builder => $user->where('name', 'like', "%{$search}%")))),
                TextColumn::make('rombel')
                    ->label('Rombel')
                    ->state(fn (PresensiHarian $record): ?string => $record->rombel->nama ?? ($record->kelompok === KelompokPresensi::Ptk ? 'Guru/Staf' : null))
                    ->placeholder('—'),
                TextColumn::make('tanggal')
                    ->label('Tanggal')
                    ->date('j M Y'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (StatusPresensi $state): string => $state->label())
                    ->color(fn (StatusPresensi $state): string => $state->warna()),
                TextColumn::make('jam_masuk')
                    ->label('Masuk')
                    ->formatStateUsing(fn (?string $state): ?string => $state === null ? null : PresensiGerbangService::tampilJam($state))
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('jam_pulang')
                    ->label('Pulang')
                    ->formatStateUsing(fn (?string $state): ?string => $state === null ? null : PresensiGerbangService::tampilJam($state))
                    ->placeholder('—'),
                TextColumn::make('menit_terlambat')
                    ->label('Terlambat')
                    ->formatStateUsing(fn (?int $state): ?string => $state === null || $state === 0 ? null : "{$state} menit")
                    ->placeholder('—'),
                TextColumn::make('sumber')
                    ->label('Sumber')
                    ->formatStateUsing(fn (SumberPresensi $state): string => $state->label()),
                TextColumn::make('keterangan')
                    ->label('Keterangan')
                    ->wrap()
                    ->placeholder('—'),
            ])
            ->filters([
                Filter::make('tanggal')
                    ->schema([
                        DatePicker::make('tanggal')
                            ->label('Tanggal')
                            ->default(fn (): string => app(WaktuSekolah::class)->hariIni()),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->where('tanggal', $data['tanggal'] ?? app(WaktuSekolah::class)->hariIni()))
                    ->indicateUsing(fn (array $data): array => [Indicator::make('Tanggal '.CarbonImmutable::parse($data['tanggal'] ?? app(WaktuSekolah::class)->hariIni())->translatedFormat('j M Y'))->removable(false)]),
                SelectFilter::make('kelompok')
                    ->label('Kelompok')
                    ->options(KelompokPresensi::options()),
                SelectFilter::make('rombel_id')
                    ->label('Rombel')
                    ->options(fn (): array => app(RombelSiswa::class)->opsiRombelTahunAjaranAktif()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(StatusPresensi::options()),
            ])
            ->recordActions([
                Action::make('koreksi')
                    ->label('Koreksi')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize('update')
                    ->modalHeading(fn (PresensiHarian $record): string => "Koreksi presensi {$record->labelOrang()}")
                    ->fillForm(fn (PresensiHarian $record): array => [
                        'status' => $record->status->value,
                        'jam_masuk' => $record->jam_masuk,
                        'jam_pulang' => $record->jam_pulang,
                        'keterangan' => $record->keterangan,
                    ])
                    ->schema([
                        Select::make('status')
                            ->label('Status')
                            ->options(fn (PresensiHarian $record): array => app(PresensiGerbangService::class)->pilihanStatusKoreksi($record->kelompok))
                            ->selectablePlaceholder(false)
                            ->required(),
                        TimePicker::make('jam_masuk')->label('Jam masuk')->seconds(false),
                        TimePicker::make('jam_pulang')->label('Jam pulang')->seconds(false),
                        TextInput::make('keterangan')
                            ->label('Keterangan')
                            ->helperText('Misalnya nomor atau perihal surat tugas. Kosongkan untuk menghapus.')
                            ->maxLength(500),
                        Textarea::make('alasan')
                            ->label('Alasan')
                            ->helperText('Wajib. Tercatat di log aktivitas atas nama Anda.')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (PresensiHarian $record, array $data, Action $action): void {
                        try {
                            app(PresensiGerbangService::class)->koreksi(self::pelaku(), $record, $data);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        }

                        Notification::make()->success()->title('Presensi dikoreksi')->send();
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
