<?php

namespace App\Filament\Guru\Pages\Perpustakaan;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Services\HasilPinjamMassal;
use App\Domains\Perpustakaan\Services\PeminjamanService;
use App\Domains\Perpustakaan\Services\PengembalianService;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Pinjam Massal di panel guru (/guru/pinjam-massal), dibuka Petugas
 * Perpustakaan (PetugasPerpustakaan::akunAdalahPetugas; bukan izin Shield)
 * dan bertanda TerbukaBagiPetugasPerpustakaan karena menjaga aksesnya
 * sendiri.
 *
 * Aksi Pinjam massal (memanggil PeminjamanService::pinjamMassal): judul
 * dipilih lewat pencarian, rombel dari tahun ajaran aktif, lalu siswa
 * anggota aktif rombel muncul tercentang semua dan boleh dikurangi. Satu
 * eksemplar per siswa; jatuh tempo dikosongkan untuk hari ini atau diisi
 * paling lama akhir semester Genap. Siswa yang sudah memegang judul itu
 * dilewati dan disebut di pemberitahuan; siswa berstatus tidak aktif atau
 * berakun nonaktif juga dilewati, lengkap dengan nama dan alasannya (aturan
 * sama dengan pinjam perorangan); stok tidak cukup hanya peringatan.
 *
 * Tabel memuat kelompok pinjam massal terbaru dengan jumlah yang belum
 * kembali. Aksi Kembalikan (PengembalianService::kembalikanKelompok)
 * mengembalikan yang masih dipinjam, kecuali siswa yang dicentang sebagai
 * pengecualian. Penolakan Service tampil di kolom formulir atau sebagai
 * pemberitahuan.
 */
class PinjamMassal extends Page implements HasTable, TerbukaBagiPetugasPerpustakaan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 93;

    protected static ?string $navigationLabel = 'Pinjam Massal';

    protected static ?string $title = 'Pinjam Massal';

    protected static ?string $slug = 'pinjam-massal';

    private const int BATAS_BARIS = 50;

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
            Action::make('pinjamMassal')
                ->label('Pinjam massal')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Pinjam massal per rombel')
                ->modalDescription('Satu eksemplar per siswa. Siswa yang sudah memegang judul ini dilewati.')
                ->modalSubmitActionLabel('Catat')
                ->schema([
                    Select::make('buku_id')
                        ->label('Judul buku')
                        ->required()
                        ->searchable()
                        ->native(false)
                        ->getSearchResultsUsing(fn (string $search): array => app(PeminjamanService::class)->cariBukuAktif($search))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => Buku::query()->whereKey($value)->value('judul')),
                    Select::make('rombel_id')
                        ->label('Rombel')
                        ->required()
                        ->native(false)
                        ->options(fn (): array => app(PeminjamanService::class)->pilihanRombel())
                        ->live()
                        ->afterStateUpdated(function (mixed $state, Set $set): void {
                            $set('siswa', is_numeric($state) ? array_keys(self::pilihanSiswa((int) $state)) : []);
                        }),
                    CheckboxList::make('siswa')
                        ->label('Siswa (semua tercentang; hapus centang yang tidak meminjam)')
                        ->options(fn (Get $get): array => is_numeric($get('rombel_id')) ? self::pilihanSiswa((int) $get('rombel_id')) : [])
                        ->required()
                        ->columns(2)
                        ->bulkToggleable(),
                    DatePicker::make('jatuh_tempo')
                        ->label('Jatuh tempo (opsional)')
                        ->helperText('Kosongkan untuk hari ini. Boleh diisi paling lama akhir semester Genap tahun ajaran aktif.')
                        ->native(false),
                    Textarea::make('keterangan')
                        ->label('Keterangan (opsional)')
                        ->rows(2)
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->catat($action, $data);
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
            ->query(fn () => KelompokPinjaman::query()
                ->with(['buku', 'rombel.tahunAjaran'])
                ->withCount(['pinjaman as belum_kembali' => fn (Builder $pinjaman): Builder => $pinjaman
                    ->where('status', StatusPinjaman::Dipinjam->value)])
                ->withCount('pinjaman as jumlah_siswa')
                ->latest('id')
                ->limit(self::BATAS_BARIS))
            ->heading('Pinjam massal terbaru')
            ->columns([
                TextColumn::make('tanggal_pinjam')->label('Tanggal')->date('j M Y'),
                TextColumn::make('buku.judul')->label('Judul')->wrap(),
                TextColumn::make('rombel.nama')->label('Rombel'),
                TextColumn::make('jumlah_siswa')->label('Siswa')->numeric(),
                TextColumn::make('belum_kembali')
                    ->label('Belum kembali')
                    ->numeric()
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'success'),
                TextColumn::make('jatuh_tempo')->label('Jatuh tempo')->date('j M Y'),
            ])
            ->paginated(false)
            ->emptyStateHeading('Belum ada pinjam massal')
            ->recordActions([
                Action::make('kembalikan')
                    ->label('Kembalikan')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->visible(fn (KelompokPinjaman $record): bool => (int) $record->getAttribute('belum_kembali') > 0)
                    ->modalHeading('Kembalikan satu kelompok')
                    ->modalDescription('Semua yang masih dipinjam dikembalikan dalam kondisi baik, kecuali siswa yang dicentang di bawah (tetap dipinjam).')
                    ->modalSubmitActionLabel('Kembalikan')
                    ->schema(fn (KelompokPinjaman $record): array => [
                        CheckboxList::make('pengecualian')
                            ->label('Pengecualian: belum mengembalikan')
                            ->options(app(PengembalianService::class)->siswaMasihMeminjam($record))
                            ->columns(2),
                    ])
                    ->action(function (KelompokPinjaman $record, array $data, Action $action): void {
                        $this->kembalikan($action, $record, array_map('intval', (array) ($data['pengecualian'] ?? [])));
                    }),
            ]);
    }

    /**
     * @return array<int, string>
     */
    private static function pilihanSiswa(int $rombelId): array
    {
        $rombel = Rombel::query()->find($rombelId);

        return $rombel === null ? [] : app(PeminjamanService::class)->pilihanSiswaRombel($rombel);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function catat(Action $action, array $data): void
    {
        try {
            $hasil = app(PeminjamanService::class)->pinjamMassal(
                self::pelaku(),
                Buku::query()->findOrFail((int) $data['buku_id']),
                Rombel::query()->findOrFail((int) $data['rombel_id']),
                array_map('intval', (array) ($data['siswa'] ?? [])),
                is_string($data['jatuh_tempo'] ?? null) && $data['jatuh_tempo'] !== '' ? $data['jatuh_tempo'] : null,
                is_string($data['keterangan'] ?? null) ? $data['keterangan'] : null,
            );
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
            $this->teruskanGalat($exception, $action, ['buku_id', 'rombel_id', 'siswa', 'jatuh_tempo', 'keterangan']);

            return;
        }

        $this->beritahu($hasil);
    }

    /**
     * @param  list<int>  $pengecualian
     */
    private function kembalikan(Action $action, KelompokPinjaman $kelompok, array $pengecualian): void
    {
        try {
            $jumlah = app(PengembalianService::class)->kembalikanKelompok(self::pelaku(), $kelompok, $pengecualian);
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
            $this->teruskanGalat($exception, $action, ['pengecualian']);

            return;
        }

        Notification::make()->success()->title("{$jumlah} pinjaman dikembalikan")->send();
    }

    /**
     * Galat pada kolom formulir dilempar ulang ke kolomnya; selain itu tampil
     * sebagai pemberitahuan.
     *
     * @param  list<string>  $kolom
     */
    private function teruskanGalat(ValidationException $exception, Action $action, array $kolom): void
    {
        $galatKolom = array_intersect_key($exception->errors(), array_flip($kolom));

        if ($galatKolom !== []) {
            throw GalatValidasi::prefix(ValidationException::withMessages($galatKolom), 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
        }

        Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();
    }

    private function beritahu(HasilPinjamMassal $hasil): void
    {
        $baris = [];

        if ($hasil->dilewati !== []) {
            $baris[] = 'Dilewati karena sudah memegang judul ini: '.implode(', ', $hasil->dilewati).'.';
        }

        if ($hasil->ditolak !== []) {
            $baris[] = 'Tidak dipinjami: '.implode(', ', array_map(
                fn (array $ditolak): string => "{$ditolak['nama']} ({$ditolak['alasan']})",
                $hasil->ditolak,
            )).'.';
        }

        Notification::make()
            ->success()
            ->title("{$hasil->jumlahDipinjam} siswa dicatat meminjam")
            ->body($baris === [] ? null : implode(' ', $baris))
            ->send();

        if ($hasil->peringatan !== null) {
            Notification::make()->warning()->title('Stok tidak mencukupi')->body($hasil->peringatan)->persistent()->send();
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
