<?php

namespace App\Filament\Guru\Pages\Perpustakaan;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\HasilPinjam;
use App\Domains\Perpustakaan\Services\PeminjamanService;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Pinjam di panel guru (/guru/pinjam), dibuka Petugas Perpustakaan
 * (PetugasPerpustakaan::akunAdalahPetugas; bukan izin Shield) dan bertanda
 * TerbukaBagiPetugasPerpustakaan karena menjaga aksesnya sendiri.
 *
 * Aksi Pinjam (hanya memanggil PeminjamanService::pinjamDariKartu): petugas
 * memindai kartu presensi siswa atau PTK (pembaca RFID mengetik kodenya,
 * kode QR ditempel, atau kamera QR di dialog: hasil pindai kamera mengisi
 * kolom kartu yang sama, jadi validasinya tetap satu jalur; logika browser
 * di pinjam-skrip) dan memilih judul lewat pencarian
 * (PeminjamanService::cariBukuAktif), tanpa barcode buku. Jatuh tempo
 * dikosongkan untuk bawaan (siswa: batas hari pengaturan; PTK: akhir
 * semester Genap) atau diisi lebih pendek. Penolakan Service tampil di
 * kolom kartu, buku, atau jatuh tempo; stok tidak cukup hanya
 * pemberitahuan peringatan. Tabel memuat pinjaman perorangan yang dicatat
 * hari ini.
 */
class Pinjam extends Page implements HasTable, TerbukaBagiPetugasPerpustakaan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowRightCircle;

    protected static ?int $navigationSort = 92;

    protected static ?string $navigationLabel = 'Pinjam';

    protected static ?string $title = 'Pinjam';

    protected static ?string $slug = 'pinjam';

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
            Action::make('pinjam')
                ->label('Pinjam')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Catat pinjaman')
                ->modalDescription('Pindai kartu presensi siswa atau guru/staf, lalu cari judul bukunya.')
                ->modalSubmitActionLabel('Catat')
                ->schema([
                    TextInput::make('kartu')
                        ->label('Kartu (pindai)')
                        ->required()
                        ->autofocus()
                        ->autocomplete(false)
                        ->maxLength(100),
                    View::make('filament.guru.pages.perpustakaan.pinjam-kamera')
                        ->key('kamera')
                        ->viewData(fn (View $component): array => [
                            'jalurKartu' => $component->getContainer()->getStatePath().'.kartu',
                        ]),
                    Select::make('buku_id')
                        ->label('Judul buku')
                        ->required()
                        ->searchable()
                        ->native(false)
                        ->getSearchResultsUsing(fn (string $search): array => app(PeminjamanService::class)->cariBukuAktif($search))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => Buku::query()->whereKey($value)->value('judul')),
                    DatePicker::make('jatuh_tempo')
                        ->label('Jatuh tempo (opsional)')
                        ->helperText('Kosongkan untuk bawaan. Siswa paling lama sesuai batas hari di Pengaturan Perpustakaan; guru/staf paling lama akhir semester Genap.')
                        ->native(false),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->catat($action, $data);
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.guru.pages.perpustakaan.pinjam-skrip'),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Pinjaman::query()
                ->with(['buku', 'siswa.user', 'ptk.user'])
                ->whereDate('tanggal_pinjam', app(WaktuSekolah::class)->hariIni())
                ->latest('id'))
            ->heading('Pinjaman hari ini')
            ->columns([
                TextColumn::make('peminjam')
                    ->label('Peminjam')
                    ->state(fn (Pinjaman $record): string => $record->siswa->user->name ?? $record->ptk->nama_lengkap ?? '-')
                    ->description(fn (Pinjaman $record): string => $record->siswa !== null ? 'Siswa' : 'Guru/staf')
                    ->wrap(),
                TextColumn::make('buku.judul')->label('Judul')->wrap(),
                TextColumn::make('jatuh_tempo')->label('Jatuh tempo')->date('j M Y'),
                TextColumn::make('status')
                    ->label('Status')
                    ->formatStateUsing(fn (mixed $state): string => $state instanceof StatusPinjaman ? $state->label() : '-')
                    ->badge(),
            ])
            ->paginated(false)
            ->emptyStateHeading('Belum ada pinjaman hari ini');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function catat(Action $action, array $data): void
    {
        try {
            $buku = Buku::query()->findOrFail((int) $data['buku_id']);
            $hasil = app(PeminjamanService::class)->pinjamDariKartu(
                self::pelaku(),
                (string) $data['kartu'],
                $buku,
                is_string($data['jatuh_tempo'] ?? null) && $data['jatuh_tempo'] !== '' ? $data['jatuh_tempo'] : null,
            );
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
            $galatKolom = array_intersect_key($exception->errors(), array_flip(['kartu', 'buku_id', 'jatuh_tempo']));

            if ($galatKolom !== []) {
                throw GalatValidasi::prefix(ValidationException::withMessages($galatKolom), 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
            }

            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

            return;
        }

        $this->beritahu($hasil);
    }

    private function beritahu(HasilPinjam $hasil): void
    {
        $pinjaman = $hasil->pinjaman->loadMissing(['buku', 'siswa.user', 'ptk.user']);
        $nama = $pinjaman->siswa->user->name ?? $pinjaman->ptk->nama_lengkap ?? '';

        Notification::make()
            ->success()
            ->title('Pinjaman dicatat')
            ->body("{$nama} meminjam {$pinjaman->buku->judul}; jatuh tempo {$pinjaman->jatuh_tempo->locale('id')->translatedFormat('j F Y')}.")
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
