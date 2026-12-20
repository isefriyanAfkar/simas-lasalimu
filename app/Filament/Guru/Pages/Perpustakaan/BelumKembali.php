<?php

namespace App\Filament\Guru\Pages\Perpustakaan;

use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\DendaService;
use App\Domains\Perpustakaan\Services\PengembalianService;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Domains\Perpustakaan\Services\PinjamanTerbuka;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Belum Kembali di panel guru (/guru/belum-kembali), dibuka Petugas
 * Perpustakaan (PetugasPerpustakaan::akunAdalahPetugas; bukan izin Shield)
 * dan bertanda TerbukaBagiPetugasPerpustakaan karena menjaga aksesnya
 * sendiri.
 *
 * Dua tampilan, diganti lewat tombol di kepala halaman. Belum kembali
 * memuat semua pinjaman berstatus Dipinjam dari semua tahun ajaran
 * (siswa dan PTK), dengan saringan rombel, tahun ajaran, jenis, dan hanya
 * yang lewat jatuh tempo; jatuh tempo yang terlewat berwarna merah. Aksi
 * baris Kembali, Kembali rusak, dan Hilang. Dikembalikan hari ini memuat
 * pinjaman yang ditutup hari ini dengan aksi Batal kembali. Daftar dibaca
 * lewat PinjamanTerbuka dan penulisan lewat PengembalianService; penolakan
 * Service tampil sebagai pemberitahuan.
 */
class BelumKembali extends Page implements HasTable, TerbukaBagiPetugasPerpustakaan
{
    use InteractsWithTable;

    public const string TAMPILAN_BELUM = 'belum_kembali';

    public const string TAMPILAN_HARI_INI = 'dikembalikan_hari_ini';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?int $navigationSort = 94;

    protected static ?string $navigationLabel = 'Belum Kembali';

    protected static ?string $title = 'Belum Kembali';

    protected static ?string $slug = 'belum-kembali';

    public string $tampilan = self::TAMPILAN_BELUM;

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return $pengguna !== null && app(PetugasPerpustakaan::class)->akunAdalahPetugas($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        $dikembalikanHariIni = $this->tampilan === self::TAMPILAN_HARI_INI;

        return [
            Action::make('gantiTampilan')
                ->label($dikembalikanHariIni ? 'Lihat yang belum kembali' : 'Lihat yang dikembalikan hari ini')
                ->icon($dikembalikanHariIni ? Heroicon::OutlinedExclamationTriangle : Heroicon::OutlinedArrowUturnLeft)
                ->color('gray')
                ->action(function (): void {
                    $this->tampilan = $this->tampilan === self::TAMPILAN_HARI_INI ? self::TAMPILAN_BELUM : self::TAMPILAN_HARI_INI;
                    $this->resetTable();
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        $terbuka = app(PinjamanTerbuka::class);

        return $table
            ->query(fn (): Builder => $this->tampilan === self::TAMPILAN_HARI_INI
                ? $terbuka->queryDikembalikanHariIni()
                : $terbuka->queryBelumKembali())
            ->heading(fn (): string => $this->tampilan === self::TAMPILAN_HARI_INI ? 'Dikembalikan hari ini' : 'Belum kembali')
            ->columns([
                TextColumn::make('peminjam')
                    ->label('Peminjam')
                    ->state(fn (Pinjaman $record): string => $record->siswa->user->name ?? $record->ptk->nama_lengkap ?? '-')
                    ->wrap(),
                TextColumn::make('rombel')
                    ->label('Rombel')
                    ->state(fn (Pinjaman $record): string => $record->rombel === null ? '-' : "{$record->rombel->nama} ({$record->rombel->tahunAjaran->nama})"),
                TextColumn::make('buku.judul')->label('Judul')->wrap(),
                TextColumn::make('jenis')
                    ->label('Jenis')
                    ->state(fn (Pinjaman $record): string => $record->jenis->label()),
                TextColumn::make('tanggal_pinjam')->label('Dipinjam')->date('j M Y'),
                TextColumn::make('jatuh_tempo')
                    ->label('Jatuh tempo')
                    ->date('j M Y')
                    ->color(fn (Pinjaman $record): ?string => $terbuka->lewatJatuhTempo($record) ? 'danger' : null),
                TextColumn::make('perkiraan_denda')
                    ->label('Perkiraan denda')
                    ->state(function (Pinjaman $record): string {
                        $nominal = app(DendaService::class)->terlambatBerjalan($record)['nominal'];

                        return $nominal > 0 ? 'Rp'.number_format($nominal, 0, ',', '.').' (belum ditagih)' : '-';
                    })
                    ->visible(fn (): bool => $this->tampilan === self::TAMPILAN_BELUM),
                TextColumn::make('tanggal_kembali')
                    ->label('Kembali')
                    ->date('j M Y')
                    ->visible(fn (): bool => $this->tampilan === self::TAMPILAN_HARI_INI),
            ])
            ->filters([
                SelectFilter::make('rombel_id')
                    ->label('Rombel')
                    ->options(fn (): array => $terbuka->pilihanRombel()),
                SelectFilter::make('tahun_ajaran_id')
                    ->label('Tahun ajaran')
                    ->options(fn (): array => $terbuka->pilihanTahunAjaran()),
                SelectFilter::make('jenis')
                    ->label('Jenis')
                    ->options(collect(JenisPinjaman::cases())->mapWithKeys(fn (JenisPinjaman $jenis): array => [$jenis->value => $jenis->label()])->all()),
                Filter::make('lewat_jatuh_tempo')
                    ->label('Hanya yang lewat jatuh tempo')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $terbuka->hanyaLewatJatuhTempo($query)),
            ])
            ->paginated([25, 50, 100])
            ->emptyStateHeading(fn (): string => $this->tampilan === self::TAMPILAN_HARI_INI ? 'Belum ada yang dikembalikan hari ini' : 'Tidak ada pinjaman yang belum kembali')
            ->recordActions([
                Action::make('kembali')
                    ->label('Kembali')
                    ->icon(Heroicon::OutlinedCheck)
                    ->visible(fn (): bool => $this->tampilan === self::TAMPILAN_BELUM)
                    ->action(function (Pinjaman $record): void {
                        $this->jalankan(fn (): Pinjaman => app(PengembalianService::class)->kembalikan(self::pelaku(), $record), 'Pinjaman dikembalikan');
                    }),
                Action::make('kembaliRusak')
                    ->label('Kembali rusak')
                    ->icon(Heroicon::OutlinedWrenchScrewdriver)
                    ->color('warning')
                    ->visible(fn (): bool => $this->tampilan === self::TAMPILAN_BELUM)
                    ->requiresConfirmation()
                    ->modalHeading('Kembali dalam kondisi rusak')
                    ->modalDescription('Buku dicatat kembali dengan kondisi rusak.')
                    ->action(function (Pinjaman $record): void {
                        $this->jalankan(fn (): Pinjaman => app(PengembalianService::class)->kembalikan(self::pelaku(), $record, KondisiKembali::Rusak), 'Pinjaman dikembalikan (rusak)');
                    }),
                Action::make('hilang')
                    ->label('Hilang')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (): bool => $this->tampilan === self::TAMPILAN_BELUM)
                    ->requiresConfirmation()
                    ->modalHeading('Nyatakan buku hilang')
                    ->modalDescription('Buku dicatat hilang dan stok tersedia berkurang sampai total diperbarui.')
                    ->action(function (Pinjaman $record): void {
                        $this->jalankan(fn (): Pinjaman => app(PengembalianService::class)->nyatakanHilang(self::pelaku(), $record), 'Buku dinyatakan hilang');
                    }),
                Action::make('batalKembali')
                    ->label('Batal kembali')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (): bool => $this->tampilan === self::TAMPILAN_HARI_INI)
                    ->requiresConfirmation()
                    ->modalHeading('Batalkan pengembalian')
                    ->modalDescription('Pinjaman kembali berstatus dipinjam.')
                    ->action(function (Pinjaman $record): void {
                        $this->jalankan(fn (): Pinjaman => app(PengembalianService::class)->batalkanPengembalian(self::pelaku(), $record), 'Pengembalian dibatalkan');
                    }),
            ]);
    }

    /**
     * Menjalankan satu panggilan Service; penolakan tampil sebagai
     * pemberitahuan.
     *
     * @param  callable(): Pinjaman  $panggilan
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
