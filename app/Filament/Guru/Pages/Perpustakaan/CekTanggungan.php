<?php

namespace App\Filament\Guru\Pages\Perpustakaan;

use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Domains\Perpustakaan\Services\PinjamanTerbuka;
use App\Domains\Perpustakaan\Services\TanggunganPerpustakaan;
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
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Cek Tanggungan di panel guru (/guru/cek-tanggungan), dibuka Petugas
 * Perpustakaan (PetugasPerpustakaan::akunAdalahPetugas; bukan izin Shield)
 * dan bertanda TerbukaBagiPetugasPerpustakaan karena menjaga aksesnya
 * sendiri.
 *
 * Aksi Cek: petugas memindai kartu presensi siswa atau guru/staf (kartu dan
 * pemegang yang tidak aktif ditolak) atau mencari nama. Pencarian nama
 * menjangkau siswa dan PTK apa pun statusnya, karena orang yang sudah
 * keluar tetap bisa menanggung pinjaman. Tabel memuat pinjaman yang belum
 * kembali milik orang itu dari semua tahun ajaran, dengan ringkasan
 * tanggungan (TanggunganPerpustakaan, P-19). Layar ini hanya membaca;
 * mengembalikan buku dilakukan di halaman Belum Kembali.
 *
 * Tabel SELALU dirender (tidak boleh disembunyikan dengan visible): halaman
 * ber-HasTable tidak merender wadah dialog aksi sendiri, wadahnya keluar
 * dari render tabel. Tanpa tabel, tombol Cek tidak membuka dialog.
 */
class CekTanggungan extends Page implements HasTable, TerbukaBagiPetugasPerpustakaan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 95;

    protected static ?string $navigationLabel = 'Cek Tanggungan';

    protected static ?string $title = 'Cek Tanggungan';

    protected static ?string $slug = 'cek-tanggungan';

    /**
     * Kunci peminjam yang sedang diperiksa ("siswa:{id}" atau "ptk:{id}").
     */
    public ?string $peminjam = null;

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
            Action::make('cek')
                ->label('Cek tanggungan')
                ->icon(Heroicon::OutlinedMagnifyingGlass)
                ->modalHeading('Cek tanggungan perpustakaan')
                ->modalDescription('Pindai kartu presensi, atau cari nama (termasuk siswa yang sudah keluar).')
                ->modalSubmitActionLabel('Cek')
                ->schema([
                    TextInput::make('kartu')
                        ->label('Kartu (pindai)')
                        ->autofocus()
                        ->autocomplete(false),
                    Select::make('peminjam')
                        ->label('Atau cari nama')
                        ->searchable()
                        ->native(false)
                        ->getSearchResultsUsing(fn (string $search): array => app(TanggunganPerpustakaan::class)->cariPeminjam(self::pelaku(), $search))
                        ->getOptionLabelUsing(fn (mixed $value): string => $this->labelPeminjam($value)),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->cek($action, $data);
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
            ->query(fn () => app(TanggunganPerpustakaan::class)->queryPinjamanTerbuka(self::pelaku(), $this->peminjam))
            ->heading(fn (): ?string => $this->peminjam === null ? null : 'Tanggungan '.$this->labelPeminjam($this->peminjam))
            ->description(fn (): ?string => $this->peminjam === null ? null : $this->ringkasan())
            ->columns([
                TextColumn::make('buku.judul')->label('Judul')->wrap(),
                TextColumn::make('rombel')
                    ->label('Rombel')
                    ->state(fn (Pinjaman $record): string => $record->rombel === null ? '-' : "{$record->rombel->nama} ({$record->rombel->tahunAjaran->nama})"),
                TextColumn::make('jenis')
                    ->label('Jenis')
                    ->state(fn (Pinjaman $record): string => $record->jenis->label()),
                TextColumn::make('tanggal_pinjam')->label('Dipinjam')->date('j M Y'),
                TextColumn::make('jatuh_tempo')
                    ->label('Jatuh tempo')
                    ->date('j M Y')
                    ->color(fn (Pinjaman $record): ?string => $terbuka->lewatJatuhTempo($record) ? 'danger' : null),
            ])
            ->paginated(false)
            ->emptyStateHeading(fn (): string => $this->peminjam === null
                ? 'Pindai kartu atau cari nama peminjam untuk melihat tanggungan perpustakaannya.'
                : 'Tidak ada pinjaman yang belum kembali');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function cek(Action $action, array $data): void
    {
        try {
            $this->peminjam = app(TanggunganPerpustakaan::class)->tentukanPeminjam(
                self::pelaku(),
                is_string($data['kartu'] ?? null) ? $data['kartu'] : null,
                is_string($data['peminjam'] ?? null) ? $data['peminjam'] : null,
            );
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
            $galatKolom = array_intersect_key($exception->errors(), array_flip(['kartu', 'peminjam']));

            if ($galatKolom !== []) {
                throw GalatValidasi::prefix(ValidationException::withMessages($galatKolom), 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
            }

            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

            return;
        }

        $this->resetTable();
    }

    private function ringkasan(): string
    {
        $tanggungan = app(TanggunganPerpustakaan::class)->tanggunganPeminjam(self::pelaku(), (string) $this->peminjam);

        return $tanggungan === [] ? 'Tidak ada tanggungan perpustakaan.' : implode(' ', $tanggungan);
    }

    private function labelPeminjam(mixed $kunci): string
    {
        if (! is_string($kunci) || $kunci === '') {
            return '';
        }

        try {
            return app(TanggunganPerpustakaan::class)->namaPeminjam(self::pelaku(), $kunci);
        } catch (ValidationException|AuthorizationException) {
            return '';
        }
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
