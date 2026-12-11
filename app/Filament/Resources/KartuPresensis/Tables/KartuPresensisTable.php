<?php

namespace App\Filament\Resources\KartuPresensis\Tables;

use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Attendance\Services\KodeKartu;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Foundation\Models\User;
use App\Filament\Support\GalatValidasi;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Newest first. No bulk action, no delete: a card is only deactivated or
 * replaced, through KartuPresensiService.
 */
class KartuPresensisTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['siswa.user', 'ptk.user']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('pemegang')
                    ->label('Pemegang')
                    ->state(fn (KartuPresensi $record): string => $record->labelPemegang())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $query): Builder => $query
                        ->whereHas('siswa', fn (Builder $siswa): Builder => $siswa->where('nis', 'like', "%{$search}%")->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', "%{$search}%")))
                        ->orWhereHas('ptk.user', fn (Builder $user): Builder => $user->where('name', 'like', "%{$search}%")))),
                TextColumn::make('kelompok')
                    ->label('Kelompok')
                    ->state(fn (KartuPresensi $record): string => $record->kelompok()->label()),
                TextColumn::make('jenis')
                    ->label('Jenis')
                    ->formatStateUsing(fn (JenisKartu $state): string => $state->label()),
                TextColumn::make('kode')
                    ->label('Kode')
                    ->fontFamily('mono')
                    ->searchable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (KartuPresensi $record): string => $record->aktif() ? 'Aktif' : "Nonaktif ({$record->alasan_nonaktif?->label()})")
                    ->color(fn (KartuPresensi $record): string => $record->aktif() ? 'success' : 'gray'),
                TextColumn::make('created_at')
                    ->label('Dibuat')
                    ->date('j M Y'),
            ])
            ->filters([
                SelectFilter::make('jenis')
                    ->label('Jenis')
                    ->options(JenisKartu::options()),
                TernaryFilter::make('aktif')
                    ->label('Status')
                    ->placeholder('Semua')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('dinonaktifkan_pada'),
                        false: fn (Builder $query): Builder => $query->whereNotNull('dinonaktifkan_pada'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->recordActions([
                Action::make('lihatQr')
                    ->label('Lihat QR')
                    ->icon(Heroicon::OutlinedQrCode)
                    ->authorize('view')
                    ->visible(fn (KartuPresensi $record): bool => $record->jenis === JenisKartu::Qr && $record->aktif())
                    ->modalHeading(fn (KartuPresensi $record): string => "Kartu QR {$record->labelPemegang()}")
                    ->modalContent(fn (KartuPresensi $record): HtmlString => self::gambar($record))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),
                Action::make('nonaktifkan')
                    ->label('Nonaktifkan')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('warning')
                    ->authorize('update')
                    ->visible(fn (KartuPresensi $record): bool => $record->aktif())
                    ->modalDescription('Kartu tidak dihapus. Scan dengan kartu ini akan ditolak.')
                    ->schema(self::isianAlasan())
                    ->action(fn (KartuPresensi $record, array $data, Action $action) => self::jalankan(
                        $action,
                        fn () => app(KartuPresensiService::class)->nonaktifkan(self::pelaku(), $record, $data),
                        'Kartu dinonaktifkan',
                    )),
                Action::make('ganti')
                    ->label('Ganti')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->authorize('update')
                    ->visible(fn (KartuPresensi $record): bool => $record->aktif())
                    ->modalDescription(fn (KartuPresensi $record): string => $record->jenis === JenisKartu::Qr
                        ? 'Kartu lama dinonaktifkan dan kartu QR baru dibuat untuk pemegang yang sama. PERINGATAN: stiker QR lama ikut tidak berlaku. Stiker QR pada kartu fisik harus dicetak ulang dan ditempel kembali.'
                        : 'Kartu lama dinonaktifkan. Tempelkan kartu RFID baru untuk pemegang yang sama.')
                    ->schema(fn (KartuPresensi $record): array => [
                        ...self::isianAlasan(),
                        TextInput::make('kode')
                            ->label('Kode kartu baru')
                            ->helperText('Klik kolom ini, lalu tempelkan kartu baru ke pembaca RFID.')
                            ->required()
                            ->maxLength(100)
                            ->visible($record->jenis === JenisKartu::Rfid),
                    ])
                    ->action(fn (KartuPresensi $record, array $data, Action $action) => self::jalankan(
                        $action,
                        fn () => app(KartuPresensiService::class)->ganti(self::pelaku(), $record, $data),
                        'Kartu diganti',
                    )),
            ]);
    }

    /**
     * @return list<Select|TextInput>
     */
    private static function isianAlasan(): array
    {
        return [
            Select::make('alasan')
                ->label('Alasan')
                ->options(AlasanNonaktifKartu::options())
                ->required(),
            TextInput::make('keterangan')
                ->label('Keterangan')
                ->maxLength(255),
        ];
    }

    private static function gambar(KartuPresensi $record): HtmlString
    {
        $gambar = e(KodeKartu::gambarQr($record->kode));
        $kode = e($record->kode);

        return new HtmlString(
            '<div style="display:flex;flex-direction:column;align-items:center;gap:0.75rem">'
            ."<img src=\"{$gambar}\" alt=\"QR {$kode}\" style=\"width:16rem;height:16rem;background:#fff;padding:0.5rem\">"
            ."<code style=\"font-size:0.875rem\">{$kode}</code>"
            ."<a href=\"{$gambar}\" download=\"kartu-{$kode}.svg\" style=\"text-decoration:underline\">Unduh gambar QR</a>"
            .'</div>'
        );
    }

    private static function jalankan(Action $action, callable $operasi, string $pesan): void
    {
        try {
            $operasi();
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
        } catch (PelanggaranAturanPresensi $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($pesan)->send();
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
