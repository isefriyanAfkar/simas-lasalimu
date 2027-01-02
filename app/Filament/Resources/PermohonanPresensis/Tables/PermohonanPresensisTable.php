<?php

namespace App\Filament\Resources\PermohonanPresensis\Tables;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\PemeriksaanPermohonan;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Filament\Support\AksiPermohonan;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\TampilanPermohonan;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Daftar permohonan izin dan sakit untuk operator. Yang menunggu diperiksa
 * paling atas, terlama lebih dulu; sesudahnya yang lain, terbaru lebih dulu.
 * Aksi Konfirmasi, Tolak, dan Batalkan hanya memanggil
 * PermohonanPresensiService. Tidak ada aksi massal dan hapus.
 */
class PermohonanPresensisTable
{
    /**
     * Pilihan filter status: nilai => label.
     *
     * @var array<string, string>
     */
    private const array STATUS = [
        'belum_diperiksa' => 'Belum diperiksa',
        'dikonfirmasi' => 'Dikonfirmasi',
        'ditolak' => 'Ditolak',
        'dibatalkan' => 'Dibatalkan',
        'gagal' => 'Ada tanggal gagal diterapkan',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['siswa.user', 'rombel.tahunAjaran', 'hari', 'pengaju', 'pemeriksa']))
            ->defaultSort(fn (Builder $query): Builder => self::urutkan($query))
            ->columns([
                TextColumn::make('siswa.user.name')
                    ->label('Siswa')
                    ->searchable(),
                TextColumn::make('rombel')
                    ->label('Rombel')
                    ->state(fn (PermohonanPresensi $record): ?string => $record->rombel?->nama)
                    ->placeholder('—'),
                TextColumn::make('izin')
                    ->label('Izin')
                    ->state(fn (PermohonanPresensi $record): string => "{$record->jenis->label()} · ".TampilanPermohonan::rentang($record))
                    ->wrap(),
                TextColumn::make('pemeriksaan')
                    ->label('Pemeriksaan')
                    ->badge()
                    ->formatStateUsing(fn (PemeriksaanPermohonan $state): string => $state->label())
                    ->color(fn (PemeriksaanPermohonan $state): string => match ($state) {
                        PemeriksaanPermohonan::BelumDiperiksa => 'warning',
                        PemeriksaanPermohonan::Dikonfirmasi => 'success',
                        PemeriksaanPermohonan::Ditolak => 'danger',
                    })
                    ->description(fn (PermohonanPresensi $record): ?string => $record->dibatalkan_pada !== null && $record->pemeriksaan !== PemeriksaanPermohonan::Ditolak ? 'Dibatalkan' : null),
                TextColumn::make('alasan')
                    ->label('Alasan')
                    ->wrap()
                    ->description(fn (PermohonanPresensi $record): ?string => $record->alasan_penolakan === null ? null : "Alasan ditolak: {$record->alasan_penolakan}"),
                TextColumn::make('status_tanggal')
                    ->label('Tiap tanggal')
                    ->state(fn (PermohonanPresensi $record): array => TampilanPermohonan::barisHari($record))
                    ->listWithLineBreaks()
                    ->wrap(),
                TextColumn::make('pengaju.name')
                    ->label('Dicatat oleh')
                    ->placeholder('—'),
                TextColumn::make('pemeriksa.name')
                    ->label('Diperiksa oleh')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(self::STATUS)
                    ->query(fn (Builder $query, array $data): Builder => self::saring($query, $data['value'] ?? null)),
                SelectFilter::make('rombel_id')
                    ->label('Rombel')
                    ->options(fn (): array => app(RombelSiswa::class)->opsiRombelTahunAjaranAktif()),
            ])
            ->recordActions([
                AksiPermohonan::bukti(),
                self::konfirmasi(),
                self::tolak(),
                AksiPermohonan::batalkan(),
            ])
            ->emptyStateHeading('Belum ada permohonan')
            ->emptyStateDescription('Izin dan sakit yang dicatat wali kelas muncul di sini.');
    }

    /**
     * @param  Builder<PermohonanPresensi>  $query
     * @return Builder<PermohonanPresensi>
     */
    private static function urutkan(Builder $query): Builder
    {
        $menunggu = "pemeriksaan = 'belum_diperiksa' and dibatalkan_pada is null";

        return $query
            ->orderByRaw("case when {$menunggu} then 0 else 1 end")
            ->orderByRaw("case when {$menunggu} then created_at end asc")
            ->orderByRaw("case when {$menunggu} then id end asc")
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * @param  Builder<PermohonanPresensi>  $query
     * @return Builder<PermohonanPresensi>
     */
    private static function saring(Builder $query, ?string $status): Builder
    {
        return match ($status) {
            'belum_diperiksa' => $query->menungguPemeriksaan(),
            'dikonfirmasi', 'ditolak' => $query->where('pemeriksaan', $status),
            'dibatalkan' => $query->whereNotNull('dibatalkan_pada')->where('pemeriksaan', '!=', PemeriksaanPermohonan::Ditolak->value),
            'gagal' => $query->whereHas('hari', fn (Builder $hari): Builder => $hari->where('status', StatusPermohonanHari::Gagal->value)),
            default => $query,
        };
    }

    private static function konfirmasi(): Action
    {
        return Action::make('konfirmasi')
            ->label('Konfirmasi')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (PermohonanPresensi $record): bool => self::bisaDiperiksa($record))
            ->requiresConfirmation()
            ->modalHeading(fn (PermohonanPresensi $record): string => 'Konfirmasi '.AksiPermohonan::sebutan($record).'?')
            ->modalDescription('Hanya menandai sudah diperiksa. Presensi tidak berubah.')
            ->modalSubmitActionLabel('Ya, konfirmasi')
            ->action(function (PermohonanPresensi $record): void {
                try {
                    app(PermohonanPresensiService::class)->konfirmasi(AksiPermohonan::pelaku(), $record);
                } catch (ValidationException $exception) {
                    AksiPermohonan::beritahuPenolakan(AksiPermohonan::pesanPertama($exception));

                    return;
                } catch (AuthorizationException $exception) {
                    AksiPermohonan::beritahuPenolakan($exception->getMessage());

                    return;
                }

                Notification::make()->success()->title('Permohonan dikonfirmasi')->send();
            });
    }

    private static function tolak(): Action
    {
        return Action::make('tolak')
            ->label('Tolak')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (PermohonanPresensi $record): bool => self::bisaDiperiksa($record))
            ->modalHeading(fn (PermohonanPresensi $record): string => 'Tolak '.AksiPermohonan::sebutan($record).'?')
            ->modalDescription('Semua tanggalnya dibatalkan dan tidak bisa dicatat ulang oleh wali kelas.')
            ->modalSubmitActionLabel('Ya, tolak')
            ->schema([
                TextEntry::make('pratinjau')
                    ->label('Yang akan terjadi')
                    ->html()
                    ->state(fn (PermohonanPresensi $record): string|HtmlString => AksiPermohonan::pratinjau($record, denganRingkasan: false)),
                Textarea::make('alasan')
                    ->label('Alasan penolakan')
                    ->helperText('Terlihat oleh wali kelas.')
                    ->rows(3)
                    ->required()
                    ->maxLength(500),
            ])
            ->action(function (PermohonanPresensi $record, array $data, Action $action): void {
                try {
                    $hasil = app(PermohonanPresensiService::class)->tolak(AksiPermohonan::pelaku(), $record, (string) $data['alasan']);
                } catch (ValidationException $exception) {
                    if (array_key_exists('alasan', $exception->errors())) {
                        throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                    }

                    AksiPermohonan::beritahuPenolakan(AksiPermohonan::pesanPertama($exception));

                    return;
                } catch (AuthorizationException $exception) {
                    AksiPermohonan::beritahuPenolakan($exception->getMessage());

                    return;
                }

                AksiPermohonan::beritahuHasil($record->jenis, 'Permohonan ditolak', $hasil);
            });
    }

    private static function bisaDiperiksa(PermohonanPresensi $permohonan): bool
    {
        return $permohonan->pemeriksaan === PemeriksaanPermohonan::BelumDiperiksa && $permohonan->dibatalkan_pada === null;
    }
}
