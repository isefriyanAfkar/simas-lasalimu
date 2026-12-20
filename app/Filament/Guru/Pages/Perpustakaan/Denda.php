<?php

namespace App\Filament\Guru\Pages\Perpustakaan;

use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Services\DendaService;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Domains\Perpustakaan\Services\TagihanDenda;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Denda di panel guru (/guru/denda), dibuka Petugas Perpustakaan
 * (PetugasPerpustakaan::akunAdalahPetugas; bukan izin Shield) dan bertanda
 * TerbukaBagiPetugasPerpustakaan karena menjaga aksesnya sendiri.
 *
 * Daftar tagihan denda (peminjam, judul, jenis, hari, nominal, status,
 * tanggal) dibaca lewat TagihanDenda, dengan saringan status (bawaan Belum
 * dibayar) dan jenis. Aksi Lunas (konfirmasi) dan Bebaskan (alasan wajib)
 * hanya memanggil DendaService; penolakan Service tampil sebagai
 * pemberitahuan. Tanpa pembukuan kas.
 *
 * Tabel SELALU dirender (tidak boleh disembunyikan dengan visible): halaman
 * ber-HasTable tidak merender wadah dialog aksi sendiri, wadahnya keluar
 * dari render tabel. Tanpa tabel, tombol aksi tidak membuka dialog.
 */
class Denda extends Page implements HasTable, TerbukaBagiPetugasPerpustakaan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 96;

    protected static ?string $navigationLabel = 'Denda';

    protected static ?string $title = 'Denda';

    protected static ?string $slug = 'denda';

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return $pengguna !== null && app(PetugasPerpustakaan::class)->akunAdalahPetugas($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        $tagihan = app(TagihanDenda::class);

        return $table
            ->query(fn (): Builder => $tagihan->query(self::pelaku()))
            ->heading('Tagihan denda')
            ->columns([
                TextColumn::make('peminjam')
                    ->label('Peminjam')
                    ->state(fn (DendaPerpustakaan $record): string => $tagihan->namaPeminjam($record))
                    ->wrap(),
                TextColumn::make('pinjaman.buku.judul')->label('Judul')->wrap(),
                TextColumn::make('jenis')
                    ->label('Jenis')
                    ->state(fn (DendaPerpustakaan $record): string => $record->jenis->label()),
                TextColumn::make('jumlah_hari')
                    ->label('Hari')
                    ->state(fn (DendaPerpustakaan $record): string => $record->jumlah_hari === null ? '-' : (string) $record->jumlah_hari),
                TextColumn::make('nominal')
                    ->label('Nominal')
                    ->state(fn (DendaPerpustakaan $record): string => 'Rp'.number_format($record->nominal, 0, ',', '.')),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (DendaPerpustakaan $record): string => $record->status->label())
                    ->color(fn (DendaPerpustakaan $record): string => match ($record->status) {
                        StatusDenda::BelumDibayar => 'warning',
                        StatusDenda::Lunas => 'success',
                        StatusDenda::Dibebaskan => 'gray',
                    }),
                TextColumn::make('created_at')->label('Ditagih')->date('j M Y'),
                TextColumn::make('diselesaikan_pada')->label('Selesai')->date('j M Y')->placeholder('-'),
                TextColumn::make('alasan_dibebaskan')->label('Alasan dibebaskan')->placeholder('-')->wrap()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(StatusDenda::cases())->mapWithKeys(fn (StatusDenda $status): array => [$status->value => $status->label()])->all())
                    ->default(StatusDenda::BelumDibayar->value),
                SelectFilter::make('jenis')
                    ->label('Jenis')
                    ->options(collect(JenisDenda::cases())->mapWithKeys(fn (JenisDenda $jenis): array => [$jenis->value => $jenis->label()])->all()),
            ])
            ->paginated([25, 50, 100])
            ->emptyStateHeading('Tidak ada tagihan denda')
            ->recordActions([
                Action::make('lunasi')
                    ->label('Lunas')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->visible(fn (DendaPerpustakaan $record): bool => $record->status === StatusDenda::BelumDibayar)
                    ->requiresConfirmation()
                    ->modalHeading('Tandai denda lunas')
                    ->modalDescription('Tagihan ditandai sudah dibayar dan tidak bisa diubah lagi.')
                    ->action(function (DendaPerpustakaan $record): void {
                        $this->jalankan(fn (): DendaPerpustakaan => app(DendaService::class)->lunasi(self::pelaku(), $record), 'Denda dilunasi');
                    }),
                Action::make('bebaskan')
                    ->label('Bebaskan')
                    ->icon(Heroicon::OutlinedHandRaised)
                    ->color('gray')
                    ->visible(fn (DendaPerpustakaan $record): bool => $record->status === StatusDenda::BelumDibayar)
                    ->modalHeading('Bebaskan denda')
                    ->modalDescription('Tagihan dibebaskan dan tidak bisa diubah lagi. Alasan wajib diisi.')
                    ->schema([
                        Textarea::make('alasan')
                            ->label('Alasan pembebasan')
                            ->required()
                            ->maxLength(500)
                            ->rows(3),
                    ])
                    ->action(function (DendaPerpustakaan $record, array $data): void {
                        $this->jalankan(fn (): DendaPerpustakaan => app(DendaService::class)->bebaskan(self::pelaku(), $record, is_string($data['alasan'] ?? null) ? $data['alasan'] : ''), 'Denda dibebaskan');
                    }),
            ]);
    }

    /**
     * Menjalankan satu panggilan Service; penolakan tampil sebagai
     * pemberitahuan.
     *
     * @param  callable(): DendaPerpustakaan  $panggilan
     */
    private function jalankan(callable $panggilan, string $pesanBerhasil): void
    {
        try {
            $panggilan();
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

            return;
        }

        Notification::make()->success()->title($pesanBerhasil)->send();
    }

    private static function pengguna(): ?User
    {
        $pengguna = Filament::auth()->user();

        return $pengguna instanceof User ? $pengguna : null;
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
