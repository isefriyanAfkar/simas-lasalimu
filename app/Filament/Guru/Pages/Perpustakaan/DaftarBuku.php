<?php

namespace App\Filament\Guru\Pages\Perpustakaan;

use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Enums\JenisBuku;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Services\BukuService;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Domains\Perpustakaan\Services\StokBuku;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Daftar Buku di panel guru (/guru/daftar-buku), dibuka Petugas Perpustakaan
 * (PetugasPerpustakaan::akunAdalahPetugas; bukan izin Shield). Halaman ini
 * bertanda TerbukaBagiPetugasPerpustakaan karena menjaga aksesnya sendiri,
 * dan tidak terbuka bagi Petugas Persuratan.
 *
 * Daftar dibaca lewat StokBuku::denganHitungan; kolom Tersedia boleh
 * negatif dan tampil merah sebagai peringatan, tidak pernah menolak apa
 * pun. Aksi (hanya memanggil BukuService): Tambah buku, Ubah (tanpa jumlah
 * total), Catat ulang total, Nonaktifkan atau Aktifkan, dan Hapus (hanya
 * buku yang belum pernah dipinjam). Penolakan Service tampil di kolom
 * formulir atau sebagai pemberitahuan.
 */
class DaftarBuku extends Page implements HasTable, TerbukaBagiPetugasPerpustakaan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 90;

    protected static ?string $navigationLabel = 'Daftar Buku';

    protected static ?string $title = 'Daftar Buku';

    protected static ?string $slug = 'daftar-buku';

    /**
     * Kolom formulir isian; galat Service pada kolom ini tampil di kolom.
     *
     * @var list<string>
     */
    private const array KOLOM_FORM = [
        'judul', 'pengarang', 'penerbit', 'tahun_terbit', 'jenis', 'mata_pelajaran_id', 'tingkat', 'keterangan', 'jumlah_total',
    ];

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
        return [
            Action::make('tambah')
                ->label('Tambah buku')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Tambah buku')
                ->modalSubmitActionLabel('Simpan')
                ->fillForm(['jenis' => JenisBuku::Umum->value, 'jumlah_total' => 0])
                ->schema([
                    ...self::skemaIsian(),
                    TextInput::make('jumlah_total')
                        ->label('Jumlah total (hitungan fisik)')
                        ->numeric()
                        ->integer()
                        ->required()
                        ->minValue(0),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->jalankan($action, 'Buku ditambahkan', fn (User $pelaku) => app(BukuService::class)->tambah($pelaku, $data));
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
        $stok = app(StokBuku::class);

        return $table
            ->query(fn (): Builder => $stok->denganHitungan(Buku::query()))
            ->defaultSort('judul')
            ->columns([
                TextColumn::make('judul')
                    ->label('Judul')
                    ->description(fn (Buku $record): ?string => $record->pengarang)
                    ->searchable(['judul', 'pengarang'])
                    ->sortable()
                    ->wrap(),
                TextColumn::make('jenis')
                    ->label('Jenis')
                    ->formatStateUsing(fn (JenisBuku|string|null $state): string => $state instanceof JenisBuku ? $state->label() : (string) $state)
                    ->badge(),
                TextColumn::make('jumlah_total')
                    ->label('Total')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('sedang_dipinjam')
                    ->label('Dipinjam')
                    ->numeric(),
                TextColumn::make('tersedia')
                    ->label('Tersedia')
                    ->state(fn (Buku $record): int => $stok->tersediaDari($record))
                    ->numeric()
                    ->color(fn (int $state): string => $state < 0 ? 'danger' : 'success')
                    ->weight(fn (int $state): ?string => $state < 0 ? 'bold' : null)
                    ->tooltip(fn (int $state): ?string => $state < 0 ? 'Stok minus: hitungan total lebih kecil daripada yang tercatat keluar. Catat ulang total setelah dihitung fisik.' : null),
                IconColumn::make('aktif')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('jenis')
                    ->label('Jenis')
                    ->options(JenisBuku::opsi()),
                TernaryFilter::make('aktif')
                    ->label('Status')
                    ->placeholder('Semua')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->recordActions([
                Action::make('ubah')
                    ->label('Ubah')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->color('gray')
                    ->modalHeading('Ubah buku')
                    ->modalDescription('Jumlah total tidak diubah di sini; pakai Catat ulang total.')
                    ->modalSubmitActionLabel('Simpan')
                    ->fillForm(fn (Buku $record): array => [
                        'judul' => $record->judul,
                        'pengarang' => $record->pengarang,
                        'penerbit' => $record->penerbit,
                        'tahun_terbit' => $record->tahun_terbit,
                        'jenis' => $record->jenis->value,
                        'mata_pelajaran_id' => $record->mata_pelajaran_id,
                        'tingkat' => $record->tingkat?->value,
                        'keterangan' => $record->keterangan,
                    ])
                    ->schema(self::skemaIsian())
                    ->action(function (Buku $record, array $data, Action $action): void {
                        $this->jalankan($action, 'Buku diubah', fn (User $pelaku) => app(BukuService::class)->ubah($pelaku, $record, $data));
                    }),
                Action::make('catatUlangTotal')
                    ->label('Catat ulang total')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->color('gray')
                    ->modalHeading('Catat ulang total')
                    ->modalDescription('Isi hasil hitung fisik terbaru. Buku hilang yang dicatat sebelum ini tidak dipotong lagi.')
                    ->modalSubmitActionLabel('Simpan')
                    ->fillForm(fn (Buku $record): array => ['jumlah_total' => $record->jumlah_total])
                    ->schema([
                        TextInput::make('jumlah_total')
                            ->label('Jumlah total (hitungan fisik)')
                            ->numeric()
                            ->integer()
                            ->required()
                            ->minValue(0),
                    ])
                    ->action(function (Buku $record, array $data, Action $action): void {
                        $this->jalankan($action, 'Total dicatat ulang', fn (User $pelaku) => app(BukuService::class)->catatUlangTotal($pelaku, $record, (int) $data['jumlah_total']));
                    }),
                Action::make('nonaktifkan')
                    ->label('Nonaktifkan')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('gray')
                    ->visible(fn (Buku $record): bool => $record->aktif)
                    ->requiresConfirmation()
                    ->modalHeading('Nonaktifkan buku')
                    ->modalDescription('Buku tidak muncul di pilihan pinjam; riwayat pinjaman tetap.')
                    ->action(function (Buku $record, Action $action): void {
                        $this->jalankan($action, 'Buku dinonaktifkan', fn (User $pelaku) => app(BukuService::class)->nonaktifkan($pelaku, $record));
                    }),
                Action::make('aktifkan')
                    ->label('Aktifkan')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->visible(fn (Buku $record): bool => ! $record->aktif)
                    ->action(function (Buku $record, Action $action): void {
                        $this->jalankan($action, 'Buku diaktifkan', fn (User $pelaku) => app(BukuService::class)->aktifkan($pelaku, $record));
                    }),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Hapus buku')
                    ->modalDescription('Hanya buku yang belum pernah dipinjam yang bisa dihapus. Selain itu, nonaktifkan saja.')
                    ->action(function (Buku $record, Action $action): void {
                        $this->jalankan($action, 'Buku dihapus', fn (User $pelaku) => app(BukuService::class)->hapus($pelaku, $record));
                    }),
            ]);
    }

    /**
     * @return list<TextInput|Select|Textarea>
     */
    private static function skemaIsian(): array
    {
        $layanan = app(BukuService::class);

        return [
            TextInput::make('judul')->label('Judul')->required()->maxLength(255),
            TextInput::make('pengarang')->label('Pengarang')->maxLength(150),
            TextInput::make('penerbit')->label('Penerbit')->maxLength(150),
            TextInput::make('tahun_terbit')->label('Tahun terbit')->numeric()->integer(),
            Select::make('jenis')->label('Jenis')->options(JenisBuku::opsi())->required()->native(false),
            Select::make('mata_pelajaran_id')->label('Mata pelajaran')->options($layanan->pilihanMapel())->searchable()->native(false),
            Select::make('tingkat')->label('Tingkat')->options($layanan->pilihanTingkat())->native(false),
            Textarea::make('keterangan')->label('Keterangan')->rows(2)->maxLength(2000),
        ];
    }

    private function jalankan(Action $action, string $pesanBerhasil, callable $kerja): void
    {
        try {
            $kerja(self::pelaku());
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
            $galatKolom = array_intersect_key($exception->errors(), array_flip(self::KOLOM_FORM));

            if ($galatKolom !== []) {
                throw GalatValidasi::prefix(ValidationException::withMessages($galatKolom), 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
            }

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
