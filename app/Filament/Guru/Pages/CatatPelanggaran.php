<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\SumberPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PilihanAturanPoin;
use App\Domains\Kesiswaan\Services\PilihanSiswaPoin;
use App\Domains\Kesiswaan\Services\PoinService;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\People\Models\Siswa;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\KhususGuru;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Catat Pelanggaran di panel guru (/guru/catat-pelanggaran), untuk guru BK
 * dan Pembina Kesiswaan (PetugasKesiswaan::bolehMencatatPelanggaran). Semua
 * penulisan lewat PoinService; tabel pelanggaran tahun ajaran aktif dibaca
 * lewat PoinSiswa::queryCatatan, jadi baris rahasia hanya sampai ke BK
 * (Pembina tidak pernah menerimanya). Butir yang ditawarkan dari
 * PilihanAturanPoin::pelanggaranUntuk: butir rahasia hanya untuk BK, dan
 * PoinService menolaknya juga kalau form dimanipulasi.
 *
 * Pembatalan catatan manual (alasan wajib) hanya untuk BK
 * (PetugasKesiswaan::akunAdalahBk): tombolnya tersembunyi dan pemanggilan
 * langsung ditolak untuk Pembina. Halaman guru tidak memakai izin Shield.
 */
class CatatPelanggaran extends Page implements HasTable
{
    use InteractsWithTable;
    use KhususGuru;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Catat Pelanggaran';

    protected static ?string $title = 'Catat Pelanggaran';

    protected static ?string $slug = 'catat-pelanggaran';

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return static::penggunaAdalahGuruAktif() && $pengguna !== null && app(PetugasKesiswaan::class)->bolehMencatatPelanggaran($pengguna);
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

    protected function getHeaderActions(): array
    {
        return [
            Action::make('catatPelanggaran')
                ->label('Catat pelanggaran')
                ->icon(Heroicon::OutlinedPlus)
                ->modalDescription('Pelanggaran menambah poin pelanggaran siswa. Butir rahasia hanya muncul untuk guru BK.')
                ->fillForm(fn (): array => ['tanggal' => app(WaktuSekolah::class)->hariIni()])
                ->schema([
                    Select::make('siswa_id')
                        ->label('Siswa')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => app(PilihanSiswaPoin::class)->cari($search, self::pelaku()))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => is_numeric($value) ? app(PilihanSiswaPoin::class)->label((int) $value, self::pelaku()) : null)
                        ->helperText('Ketik nama atau NIS. Hanya siswa aktif yang punya rombel di tahun ajaran aktif.')
                        ->required(),
                    Select::make('aturan_poin_id')
                        ->label('Pelanggaran')
                        ->options(fn (): array => app(PilihanAturanPoin::class)->pelanggaranUntuk(self::pelaku())
                            ->mapWithKeys(fn (AturanPoin $aturan): array => [(int) $aturan->getKey() => "{$aturan->kode} — {$aturan->uraian} ({$aturan->poin} poin)"])
                            ->all())
                        ->searchable()
                        ->required(),
                    DatePicker::make('tanggal')
                        ->label('Tanggal')
                        ->maxDate(fn (): string => app(WaktuSekolah::class)->hariIni())
                        ->validationMessages(['before_or_equal' => 'Tanggal tidak boleh sesudah hari ini.'])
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
                            ?? throw ValidationException::withMessages(['aturan_poin_id' => 'Pilih pelanggaran yang ada di daftar.']);

                        app(PoinService::class)->catatPelanggaran(self::pelaku(), $siswa, $aturan, $data['tanggal'], $data['keterangan'] ?? null);
                    }, 'Pelanggaran dicatat');
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(PoinSiswa::class)->queryCatatan(self::pelaku(), JenisPoin::Pelanggaran)->with(['siswa.user', 'rombel', 'aturan', 'pencatat']))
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
                    ->label('Pelanggaran')
                    ->state(fn (CatatanPoin $record): string => "{$record->aturan->kode} — {$record->aturan->uraian}")
                    ->wrap(),
                TextColumn::make('poin')
                    ->label('Poin'),
                TextColumn::make('rahasia_label')
                    ->label('Rahasia')
                    ->badge()
                    ->color('warning')
                    ->state(fn (CatatanPoin $record): ?string => $record->rahasia ? 'Rahasia' : null),
                TextColumn::make('pencatat.name')
                    ->label('Dicatat oleh')
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (CatatanPoin $record): string => $record->dibatalkan() ? 'Dibatalkan' : 'Berlaku')
                    ->color(fn (string $state): string => $state === 'Berlaku' ? 'success' : 'gray'),
            ])
            ->emptyStateHeading('Belum ada catatan pelanggaran')
            ->emptyStateDescription('Catat pelanggaran pertama lewat tombol Catat pelanggaran. Siswa harus punya rombel di tahun ajaran aktif.')
            ->recordActions([
                Action::make('batalkan')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->modalDescription(fn (CatatanPoin $record): string => 'Batalkan pelanggaran '.$record->siswa->user->name.': '.$record->aturan->kode.' — '.$record->aturan->uraian.' ('.$record->poin.' poin)? Poin ini dikurangkan dari total siswa. Catatannya tidak dihapus dan tetap terlihat sebagai dibatalkan.')
                    ->visible(fn (CatatanPoin $record): bool => self::bolehMembatalkan() && ! $record->dibatalkan() && $record->sumber === SumberPoin::Manual && $record->jenis === JenisPoin::Pelanggaran && $record->aturan->kode !== AturanPoin::KODE_SALDO_AWAL)
                    ->authorize(fn (): bool => self::bolehMembatalkan())
                    ->schema([
                        Textarea::make('alasan')
                            ->label('Alasan pembatalan')
                            ->rows(2)
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (CatatanPoin $record, array $data, Action $action): void {
                        abort_unless(self::bolehMembatalkan(), 403);

                        $this->jalankan($action, fn () => app(PoinService::class)->batal(self::pelaku(), $record, $data['alasan']), 'Catatan pelanggaran dibatalkan');
                    }),
            ]);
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

    private static function bolehMembatalkan(): bool
    {
        $pengguna = self::pengguna();

        return $pengguna !== null && app(PetugasKesiswaan::class)->akunAdalahBk($pengguna);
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
