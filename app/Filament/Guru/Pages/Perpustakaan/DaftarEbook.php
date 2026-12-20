<?php

namespace App\Filament\Guru\Pages\Perpustakaan;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Models\Ebook;
use App\Domains\Perpustakaan\Services\BukuService;
use App\Domains\Perpustakaan\Services\EbookService;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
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
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Daftar E-book di panel guru (/guru/daftar-ebook), dibuka Petugas
 * Perpustakaan (PetugasPerpustakaan::akunAdalahPetugas; bukan izin Shield)
 * dan bertanda TerbukaBagiPetugasPerpustakaan karena menjaga aksesnya
 * sendiri. E-book hanya tautan ke sumber luar; aksi (hanya memanggil
 * EbookService): Tambah, Ubah, Nonaktifkan atau Aktifkan, dan Hapus
 * permanen. Penolakan Service tampil di kolom formulir atau sebagai
 * pemberitahuan.
 */
class DaftarEbook extends Page implements HasTable, TerbukaBagiPetugasPerpustakaan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?int $navigationSort = 91;

    protected static ?string $navigationLabel = 'Daftar E-book';

    protected static ?string $title = 'Daftar E-book';

    protected static ?string $slug = 'daftar-ebook';

    /**
     * @var list<string>
     */
    private const array KOLOM_FORM = ['judul', 'url', 'mata_pelajaran_id', 'tingkat'];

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
                ->label('Tambah e-book')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Tambah e-book')
                ->modalSubmitActionLabel('Simpan')
                ->schema(self::skemaIsian())
                ->action(function (array $data, Action $action): void {
                    $this->jalankan($action, 'E-book ditambahkan', fn (User $pelaku) => app(EbookService::class)->tambah($pelaku, $data));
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
        return $table
            ->query(fn () => Ebook::query()->with('mataPelajaran'))
            ->defaultSort('judul')
            ->columns([
                TextColumn::make('judul')->label('Judul')->searchable()->sortable()->wrap(),
                TextColumn::make('mataPelajaran.nama')->label('Mata pelajaran')->placeholder('-'),
                TextColumn::make('tingkat')
                    ->label('Tingkat')
                    ->formatStateUsing(fn (mixed $state): string => $state instanceof Tingkat ? $state->label() : '-'),
                TextColumn::make('url')
                    ->label('Tautan')
                    ->limit(50)
                    ->url(fn (Ebook $record): string => $record->url, shouldOpenInNewTab: true),
                IconColumn::make('aktif')->label('Aktif')->boolean(),
            ])
            ->filters([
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
                    ->modalHeading('Ubah e-book')
                    ->modalSubmitActionLabel('Simpan')
                    ->fillForm(fn (Ebook $record): array => [
                        'judul' => $record->judul,
                        'url' => $record->url,
                        'mata_pelajaran_id' => $record->mata_pelajaran_id,
                        'tingkat' => $record->tingkat?->value,
                    ])
                    ->schema(self::skemaIsian())
                    ->action(function (Ebook $record, array $data, Action $action): void {
                        $this->jalankan($action, 'E-book diubah', fn (User $pelaku) => app(EbookService::class)->ubah($pelaku, $record, $data));
                    }),
                Action::make('nonaktifkan')
                    ->label('Nonaktifkan')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('gray')
                    ->visible(fn (Ebook $record): bool => $record->aktif)
                    ->action(function (Ebook $record, Action $action): void {
                        $this->jalankan($action, 'E-book dinonaktifkan', fn (User $pelaku) => app(EbookService::class)->nonaktifkan($pelaku, $record));
                    }),
                Action::make('aktifkan')
                    ->label('Aktifkan')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->visible(fn (Ebook $record): bool => ! $record->aktif)
                    ->action(function (Ebook $record, Action $action): void {
                        $this->jalankan($action, 'E-book diaktifkan', fn (User $pelaku) => app(EbookService::class)->aktifkan($pelaku, $record));
                    }),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Hapus e-book')
                    ->modalDescription('E-book dihapus permanen dari daftar. Tautan aslinya tidak terpengaruh.')
                    ->action(function (Ebook $record, Action $action): void {
                        $this->jalankan($action, 'E-book dihapus', fn (User $pelaku) => app(EbookService::class)->hapus($pelaku, $record));
                    }),
            ]);
    }

    /**
     * @return list<TextInput|Select>
     */
    private static function skemaIsian(): array
    {
        $buku = app(BukuService::class);

        return [
            TextInput::make('judul')->label('Judul')->required()->maxLength(255),
            TextInput::make('url')->label('Alamat (URL)')->required()->maxLength(2048)->placeholder('https://...'),
            Select::make('mata_pelajaran_id')->label('Mata pelajaran')->options($buku->pilihanMapel())->searchable()->native(false),
            Select::make('tingkat')->label('Tingkat')->options($buku->pilihanTingkat())->native(false),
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
