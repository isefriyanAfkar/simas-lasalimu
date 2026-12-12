<?php

namespace App\Filament\Resources\AturanPoins\Tables;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\BabPoin;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\KategoriPoin;
use App\Domains\Kesiswaan\Services\AturanPoinService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Tidak ada aksi hapus atau aksi massal: butir hanya dinonaktifkan.
 * Butir berpemicu otomatis (II.A.1, II.B.1, II.B.4) tidak ditawari
 * Nonaktifkan karena poin otomatis dari presensi memakainya; butir saldo
 * awal tidak ditawari Ubah maupun Nonaktifkan (Policy dan Service).
 */
class AturanPoinsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('kategori'))
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderBy(KategoriPoin::query()->select('urutan')->whereColumn('kategori_poin.id', 'aturan_poin.kategori_poin_id'))
                ->orderBy('aturan_poin.urutan'))
            ->columns([
                TextColumn::make('kode')
                    ->label('Kode')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('uraian')
                    ->label('Uraian')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('poin')
                    ->label('Poin')
                    ->sortable(),
                TextColumn::make('kategori_label')
                    ->label('Kategori')
                    ->state(fn (AturanPoin $record): string => $record->kategori->label())
                    ->wrap(),
                TextColumn::make('rahasia')
                    ->label('Rahasia')
                    ->badge()
                    ->color('danger')
                    ->state(fn (AturanPoin $record): ?string => $record->kategori->rahasia ? 'Rahasia' : null),
                TextColumn::make('pemicu_otomatis')
                    ->label('Pemicu otomatis')
                    ->badge()
                    ->placeholder('—')
                    ->state(fn (AturanPoin $record): ?string => $record->pemicu_otomatis?->label()),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (AturanPoin $record): string => $record->aktif() ? 'Aktif' : 'Nonaktif')
                    ->color(fn (string $state): string => $state === 'Aktif' ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('jenis')
                    ->label('Jenis')
                    ->options(collect(JenisPoin::cases())->mapWithKeys(fn (JenisPoin $jenis): array => [$jenis->value => $jenis->label()])->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, string $jenis): Builder => $query->whereHas('kategori', fn (Builder $kategori): Builder => $kategori->where('jenis', $jenis)),
                    )),
                SelectFilter::make('bab')
                    ->label('Bab')
                    ->options(collect(BabPoin::cases())->mapWithKeys(fn (BabPoin $bab): array => [$bab->value => "Bab {$bab->value} {$bab->label()}"])->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, string $bab): Builder => $query->whereHas('kategori', fn (Builder $kategori): Builder => $kategori->where('bab', $bab)),
                    )),
                TernaryFilter::make('status')
                    ->label('Status')
                    ->placeholder('Semua')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('aturan_poin.dinonaktifkan_pada'),
                        false: fn (Builder $query): Builder => $query->whereNotNull('aturan_poin.dinonaktifkan_pada'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->emptyStateHeading('Belum ada aturan poin')
            ->emptyStateDescription('Jalankan data acuan tata tertib (AturanPoinSeeder), atau tambah butir lewat tombol Tambah butir.')
            ->recordActions([
                EditAction::make(),
                Action::make('nonaktifkan')
                    ->label('Nonaktifkan')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('Butir tidak muncul lagi di pilihan pencatatan. Catatan yang sudah ada tetap, dan butir bisa diaktifkan lagi.')
                    ->visible(fn (AturanPoin $record): bool => $record->aktif() && $record->pemicu_otomatis === null)
                    ->authorize('update')
                    ->action(fn (AturanPoin $record) => self::jalankan(
                        fn () => app(AturanPoinService::class)->nonaktifkan(self::pelaku(), $record),
                        "Aturan {$record->kode} dinonaktifkan",
                    )),
                Action::make('aktifkan')
                    ->label('Aktifkan')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('Butir muncul lagi di pilihan pencatatan.')
                    ->hidden(fn (AturanPoin $record): bool => $record->aktif())
                    ->authorize('update')
                    ->action(fn (AturanPoin $record) => self::jalankan(
                        fn () => app(AturanPoinService::class)->aktifkan(self::pelaku(), $record),
                        "Aturan {$record->kode} diaktifkan",
                    )),
            ]);
    }

    /**
     * Menjalankan aksi Service dan menampilkan penolakannya sebagai
     * notifikasi, bukan galat halaman.
     */
    private static function jalankan(callable $aksi, string $judulBerhasil): void
    {
        try {
            $aksi();
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title(collect($exception->errors())->flatten()->first() ?? 'Aksi ditolak')->send();

            return;
        }

        Notification::make()->success()->title($judulBerhasil)->send();
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
