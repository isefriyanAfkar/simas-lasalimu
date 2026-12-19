<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PilihanSiswaPoin;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\KhususGuru;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Skorsing di panel guru (/guru/skorsing): dibuka guru BK dan kepala sekolah
 * (PoinSiswa::bolehMelihatRahasia). Daftar skorsing tahun ajaran aktif dibaca
 * lewat PoinSiswa::querySkorsing, disaring menurut status (bawaan: berlaku).
 * Aksi Catat skorsing dan Batalkan hanya tampil untuk guru BK
 * (PetugasKesiswaan::akunAdalahBk) dan memanggil SkorsingService; penolakan
 * Service tampil di field form aksi. Kepala sekolah hanya melihat. Tidak ada
 * aksi ubah: koreksi adalah batal lalu catat ulang. Pilihan siswa dan dasar
 * dibaca lewat PilihanSiswaPoin dan PoinSiswa. Halaman guru tidak memakai
 * izin Shield.
 */
class Skorsing extends Page implements HasTable
{
    use InteractsWithTable;
    use KhususGuru;

    protected string $view = 'filament.guru.pages.skorsing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNoSymbol;

    protected static ?int $navigationSort = 65;

    protected static ?string $navigationLabel = 'Skorsing';

    protected static ?string $title = 'Skorsing';

    protected static ?string $slug = 'skorsing';

    private const string BERLAKU = 'berlaku';

    private const string DIBATALKAN = 'dibatalkan';

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return static::penggunaAdalahGuruAktif() && $pengguna !== null && app(PoinSiswa::class)->bolehMelihatRahasia($pengguna);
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
            Action::make('catat')
                ->label('Catat skorsing')
                ->icon(Heroicon::OutlinedPlus)
                ->visible(fn (): bool => self::adalahBk())
                ->modalHeading('Catat skorsing')
                ->schema([
                    Select::make('siswa_id')
                        ->label('Siswa')
                        ->placeholder('Ketik nama atau NIS')
                        ->searchable()
                        ->live()
                        ->required()
                        ->getSearchResultsUsing(fn (string $search): array => app(PilihanSiswaPoin::class)->cari($search, self::pelaku()))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => is_numeric($value) ? app(PilihanSiswaPoin::class)->label((int) $value, self::pelaku()) : null)
                        ->afterStateUpdated(fn (Set $set): mixed => $set('tindak_lanjut_poin_id', null)),
                    DatePicker::make('tanggal_mulai')
                        ->label('Tanggal mulai')
                        ->live()
                        ->afterStateUpdated(fn (DatePicker $component) => self::hapusGalatTanggal($component))
                        ->required(),
                    DatePicker::make('tanggal_selesai')
                        ->label('Tanggal selesai')
                        ->helperText('Hari terakhir skorsing, termasuk dihitung.')
                        ->live()
                        ->afterStateUpdated(fn (DatePicker $component) => self::hapusGalatTanggal($component))
                        ->required(),
                    Select::make('tindak_lanjut_poin_id')
                        ->label('Dasar (tindak lanjut tahap 80)')
                        ->placeholder('Tanpa dasar')
                        ->options(fn (Get $get): array => is_numeric($get('siswa_id')) ? app(PoinSiswa::class)->pilihanDasarSkorsing((int) $get('siswa_id'), self::pelaku()) : [])
                        ->helperText('Boleh dikosongkan.'),
                    Textarea::make('catatan')
                        ->label('Catatan')
                        ->rows(3)
                        ->maxLength(2000),
                ])
                ->action(function (array $data, Action $action): void {
                    try {
                        app(SkorsingService::class)->catat(self::pelaku(), $data);
                    } catch (ValidationException $exception) {
                        throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                    }

                    Notification::make()->success()->title('Skorsing dicatat')->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(PoinSiswa::class)->querySkorsing(self::pelaku())->with(['siswa.user', 'rombel']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tanggal_mulai')->orderByDesc('id'))
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([self::BERLAKU => 'Berlaku', self::DIBATALKAN => 'Dibatalkan'])
                    ->default(self::BERLAKU)
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        self::BERLAKU => $query->whereNull('dibatalkan_pada'),
                        self::DIBATALKAN => $query->whereNotNull('dibatalkan_pada'),
                        default => $query,
                    }),
            ])
            ->columns([
                TextColumn::make('siswa.user.name')
                    ->label('Siswa')
                    ->searchable(),
                TextColumn::make('rombel.nama')
                    ->label('Rombel'),
                TextColumn::make('tanggal_mulai')
                    ->label('Mulai')
                    ->date('d M Y'),
                TextColumn::make('tanggal_selesai')
                    ->label('Selesai')
                    ->date('d M Y'),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->state(fn ($record): string => $record->dibatalkan_pada === null ? 'Berlaku' : 'Dibatalkan')
                    ->color(fn (string $state): string => $state === 'Berlaku' ? 'warning' : 'gray'),
                TextColumn::make('catatan')
                    ->label('Catatan')
                    ->placeholder('—')
                    ->wrap(),
                TextColumn::make('alasan_batal')
                    ->label('Alasan batal')
                    ->placeholder('—')
                    ->wrap(),
            ])
            ->emptyStateHeading('Tidak ada skorsing')
            ->emptyStateDescription('Skorsing yang dijatuhkan BK di tahun ajaran aktif muncul di sini.')
            ->recordActions([
                Action::make('batal')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn ($record): bool => self::adalahBk() && $record->dibatalkan_pada === null)
                    ->modalHeading('Batalkan skorsing')
                    ->modalDescription('Skorsing yang dibatalkan tidak dihapus dan tidak bisa diubah. Untuk mengoreksi tanggal, batalkan lalu catat ulang.')
                    ->schema([
                        Textarea::make('alasan')
                            ->label('Alasan pembatalan')
                            ->rows(3)
                            ->required()
                            ->maxLength(2000),
                    ])
                    ->action(function ($record, array $data, Action $action): void {
                        try {
                            app(SkorsingService::class)->batal(self::pelaku(), (int) $record->getKey(), (string) ($data['alasan'] ?? ''));
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        }

                        Notification::make()->success()->title('Skorsing dibatalkan')->send();
                    }),
            ]);
    }

    /**
     * Menghapus galat kedua field tanggal dari form aksi catat begitu salah
     * satunya diubah, karena galat rentang dari Service bisa menempel di
     * tanggal mulai maupun tanggal selesai.
     */
    private static function hapusGalatTanggal(DatePicker $komponen): void
    {
        $awalan = Str::beforeLast($komponen->getStatePath(), '.');

        $komponen->getLivewire()->resetErrorBag([$awalan.'.tanggal_mulai', $awalan.'.tanggal_selesai']);
    }

    private static function adalahBk(): bool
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
