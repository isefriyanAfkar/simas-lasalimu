<?php

namespace App\Filament\Pages;

use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\SumberPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Services\PilihanAturanPoin;
use App\Domains\Kesiswaan\Services\PilihanSiswaPoin;
use App\Domains\Kesiswaan\Services\PoinService;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\People\Models\Siswa;
use App\Filament\Support\GalatValidasi;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Catatan prestasi tahun ajaran aktif untuk operator, dan tempat operator
 * mencatat prestasi, membatalkannya, dan mencatat serta membatalkan saldo
 * awal poin dari aplikasi lama. Semua penulisan lewat PoinService; tabel dibaca lewat
 * PoinSiswa::queryCatatan (prestasi saja, dengan penyaringan rahasia
 * menurut penonton, jadi baris pelanggaran rahasia tidak pernah sampai ke
 * layar ini, juga untuk super admin). Tidak ada ekspor.
 *
 * Hak: halaman dan aksi Catat prestasi serta Batalkan memakai izin
 * Create:CatatanPrestasi. Keputusan: tidak ada izin batal prestasi
 * tersendiri, jadi izin Create:CatatanPrestasi dipakai juga sebagai hak
 * membatalkan catatan prestasi. Catat saldo awal memakai izin sendiri,
 * Create:SaldoAwalPoin, karena yang dipindahkan adalah poin pelanggaran;
 * Batalkan saldo awal memakai izin yang sama dan hanya menampilkan saldo
 * awal aktif siswa (dibaca lewat PoinSiswa::saldoAwalAktif).
 * Dikeluarkan dari Shield di config/filament-shield.php.
 */
class CatatanPrestasi extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static string|UnitEnum|null $navigationGroup = 'Kesiswaan';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Catatan Prestasi';

    protected static ?string $title = 'Catatan Prestasi';

    protected static ?string $slug = 'catatan-prestasi';

    public static function canAccess(): bool
    {
        return self::pengguna()?->can('Create:CatatanPrestasi') === true;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('catatPrestasi')
                ->label('Catat prestasi')
                ->icon(Heroicon::OutlinedPlus)
                ->modalDescription('Prestasi menambah poin prestasi siswa dan tidak mengurangi poin pelanggaran.')
                ->fillForm(fn (): array => ['tanggal' => app(WaktuSekolah::class)->hariIni()])
                ->schema([
                    self::pilihanSiswa(),
                    Select::make('aturan_poin_id')
                        ->label('Prestasi')
                        ->options(fn (): array => app(PilihanAturanPoin::class)->prestasi()
                            ->mapWithKeys(fn (AturanPoin $aturan): array => [(int) $aturan->getKey() => "{$aturan->kode} — {$aturan->uraian} ({$aturan->poin} poin)"])
                            ->all())
                        ->searchable()
                        ->required(),
                    DatePicker::make('tanggal')
                        ->label('Tanggal')
                        ->maxDate(fn (): string => app(WaktuSekolah::class)->hariIni())
                        ->helperText('Bawaannya hari ini. Tanggal harus di dalam semester aktif dan tidak sesudah hari ini.')
                        ->required(),
                    Textarea::make('keterangan')
                        ->label('Keterangan')
                        ->rows(2)
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->jalankan($action, function () use ($data): void {
                        $siswa = Siswa::query()->findOrFail($data['siswa_id']);
                        $aturan = AturanPoin::query()->find($data['aturan_poin_id'])
                            ?? throw ValidationException::withMessages(['aturan_poin_id' => 'Pilih prestasi yang ada di daftar.']);

                        app(PoinService::class)->catatPrestasi(self::pelaku(), $siswa, $aturan, $data['tanggal'], $data['keterangan'] ?? null);
                    }, 'Prestasi dicatat');
                }),
            Action::make('catatSaldoAwal')
                ->label('Catat saldo awal')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => self::pengguna()?->can('Create:SaldoAwalPoin') === true)
                ->authorize(fn (): bool => self::pengguna()?->can('Create:SaldoAwalPoin') === true)
                ->modalDescription('Memindahkan poin pelanggaran dari aplikasi lama, sebagai satu catatan hari ini. Paling banyak satu saldo awal per siswa di tahun ajaran aktif.')
                ->schema([
                    self::pilihanSiswa(),
                    TextInput::make('poin')
                        ->label('Poin')
                        ->helperText('Bilangan bulat 1 sampai 100.')
                        ->required()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(100)
                        ->validationMessages(array_fill_keys(
                            ['numeric', 'integer', 'min', 'max'],
                            'Poin saldo awal harus bilangan bulat antara 1 dan 100.',
                        )),
                    Textarea::make('keterangan')
                        ->label('Keterangan')
                        ->helperText('Wajib, misalnya asal poinnya.')
                        ->rows(2)
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->jalankan($action, function () use ($data): void {
                        $siswa = Siswa::query()->findOrFail($data['siswa_id']);

                        app(PoinService::class)->catatSaldoAwal(self::pelaku(), $siswa, $data['poin'], $data['keterangan']);
                    }, 'Saldo awal dicatat');
                }),
            Action::make('batalkanSaldoAwal')
                ->label('Batalkan saldo awal')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('gray')
                ->visible(fn (): bool => self::pengguna()?->can('Create:SaldoAwalPoin') === true)
                ->authorize(fn (): bool => self::pengguna()?->can('Create:SaldoAwalPoin') === true)
                ->modalDescription('Poin saldo awal dikurangkan dari total siswa, dan tahap tata tertib yang tidak lagi berlaku ikut gugur. Catatannya tidak dihapus dan tetap terlihat sebagai dibatalkan.')
                ->schema([
                    self::pilihanSiswa()->live(),
                    Text::make(fn (Get $get): string => self::uraianSaldoAwal($get('siswa_id')))
                        ->key('saldoAwalAktif')
                        ->visible(fn (Get $get): bool => filled($get('siswa_id'))),
                    Textarea::make('alasan')
                        ->label('Alasan pembatalan')
                        ->rows(2)
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->jalankan($action, function () use ($data): void {
                        $siswa = Siswa::query()->findOrFail($data['siswa_id']);
                        $saldo = app(PoinSiswa::class)->saldoAwalAktif(self::pelaku(), $siswa)
                            ?? throw ValidationException::withMessages(['siswa_id' => 'Siswa ini belum punya saldo awal di tahun ajaran aktif.']);

                        app(PoinService::class)->batal(self::pelaku(), $saldo, $data['alasan']);
                    }, 'Saldo awal dibatalkan');
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(PoinSiswa::class)->queryCatatan(self::pelaku(), JenisPoin::Prestasi)->with(['siswa.user', 'rombel', 'aturan', 'pencatat']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tanggal')->orderByDesc('id'))
            ->columns([
                TextColumn::make('tanggal')
                    ->label('Tanggal')
                    ->date('d M Y'),
                TextColumn::make('siswa.user.name')
                    ->label('Siswa')
                    ->searchable(),
                TextColumn::make('rombel_nama')
                    ->label('Rombel')
                    ->state(fn (CatatanPoin $record): string => $record->rombel->nama),
                TextColumn::make('butir')
                    ->label('Prestasi')
                    ->state(fn (CatatanPoin $record): string => "{$record->aturan->kode} — {$record->aturan->uraian}")
                    ->wrap(),
                TextColumn::make('poin')
                    ->label('Poin'),
                TextColumn::make('pencatat.name')
                    ->label('Dicatat oleh')
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (CatatanPoin $record): string => $record->dibatalkan() ? 'Dibatalkan' : 'Berlaku')
                    ->color(fn (string $state): string => $state === 'Berlaku' ? 'success' : 'gray'),
            ])
            ->emptyStateHeading('Belum ada catatan prestasi')
            ->emptyStateDescription('Catat prestasi pertama lewat tombol Catat prestasi di kanan atas. Siswa harus punya rombel di tahun ajaran aktif.')
            ->recordActions([
                Action::make('batalkan')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->modalDescription('Poin prestasi ini dikurangkan dari total siswa. Catatannya tidak dihapus dan tetap terlihat sebagai dibatalkan.')
                    ->visible(fn (CatatanPoin $record): bool => ! $record->dibatalkan() && $record->sumber === SumberPoin::Manual && $record->jenis === JenisPoin::Prestasi)
                    ->schema([
                        Textarea::make('alasan')
                            ->label('Alasan pembatalan')
                            ->rows(2)
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (CatatanPoin $record, array $data, Action $action): void {
                        $this->jalankan($action, fn () => app(PoinService::class)->batal(self::pelaku(), $record, $data['alasan']), 'Catatan prestasi dibatalkan');
                    }),
            ]);
    }

    private static function pilihanSiswa(): Select
    {
        return Select::make('siswa_id')
            ->label('Siswa')
            ->searchable()
            ->getSearchResultsUsing(fn (string $search): array => app(PilihanSiswaPoin::class)->cari($search))
            ->getOptionLabelUsing(fn (mixed $value): ?string => is_numeric($value) ? app(PilihanSiswaPoin::class)->label((int) $value) : null)
            ->helperText('Ketik nama atau NIS. Hanya siswa aktif yang punya rombel di tahun ajaran aktif.')
            ->required();
    }

    /**
     * Uraian saldo awal aktif siswa (poin, tanggal, keterangan) untuk modal
     * pembatalan, dibaca lewat PoinSiswa.
     */
    private static function uraianSaldoAwal(mixed $siswaId): string
    {
        $siswa = is_numeric($siswaId) ? Siswa::query()->find((int) $siswaId) : null;
        $saldo = $siswa === null ? null : app(PoinSiswa::class)->saldoAwalAktif(self::pelaku(), $siswa);

        if ($saldo === null) {
            return 'Siswa ini belum punya saldo awal di tahun ajaran aktif.';
        }

        return "Saldo awal aktif: {$saldo->poin} poin, dicatat {$saldo->tanggal->translatedFormat('d M Y')}. Keterangan: {$saldo->keterangan}";
    }

    /**
     * Menjalankan penulisan lewat Service. Penolakan field dikembalikan ke
     * field form aksi; penolakan akademik (misalnya belum ada tahun ajaran
     * aktif) tampil sebagai notifikasi.
     *
     * @param  Closure(): mixed  $penulisan
     */
    private function jalankan(Action $action, Closure $penulisan, string $judulBerhasil): void
    {
        try {
            $penulisan();
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
        } catch (PelanggaranAturanAkademik $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($judulBerhasil)->send();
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
