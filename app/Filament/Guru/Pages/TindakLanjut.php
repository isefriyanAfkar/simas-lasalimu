<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\SuratTindakLanjut;
use App\Domains\Kesiswaan\Services\TindakLanjutService;
use App\Filament\Support\GalatValidasi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Tindak Lanjut di panel guru (/guru/tindak-lanjut), hanya untuk guru BK
 * (PetugasKesiswaan::akunAdalahBk). Daftar tindak lanjut tahap tahun ajaran
 * aktif dibaca lewat PoinSiswa::queryTindakLanjut, disaring menurut status
 * (bawaan: menunggu). Aksi Selesaikan pada baris yang menunggu memanggil
 * TindakLanjutService::selesaikan; penolakan Service tampil di field form
 * aksi. Aksi Cetak surat pada baris menunggu dan selesai memanggil
 * SuratTindakLanjut::buat dan mengunduh PDF-nya: nomor surat diketik di
 * dialog (bawaannya nomor_surat baris selesai) dan tidak disimpan;
 * penolakan isian tampil di field form, penolakan lain (hak, kepala
 * sekolah belum diatur) sebagai notifikasi. Halaman guru tidak memakai izin
 * Shield.
 */
class TindakLanjut extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 60;

    protected static ?string $navigationLabel = 'Tindak Lanjut';

    protected static ?string $title = 'Tindak Lanjut';

    protected static ?string $slug = 'tindak-lanjut';

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return $pengguna !== null && app(PetugasKesiswaan::class)->akunAdalahBk($pengguna);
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
        return $table
            ->query(fn (): Builder => app(PoinSiswa::class)->queryTindakLanjut(self::pelaku())->with(['siswa.user', 'penangan']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tercapai_pada')->orderByDesc('id'))
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(StatusTindakLanjut::cases())->mapWithKeys(fn (StatusTindakLanjut $status): array => [$status->value => $status->label()])->all())
                    ->default(StatusTindakLanjut::Menunggu->value)
                    ->selectablePlaceholder(false),
            ])
            ->columns([
                TextColumn::make('siswa.user.name')
                    ->label('Siswa')
                    ->searchable(),
                TextColumn::make('rombel_nama')
                    ->label('Rombel')
                    ->state(fn (TindakLanjutPoin $record): ?string => app(RombelSiswa::class)->rombelTahunAjaranAktif($record->siswa)?->nama)
                    ->visibleFrom('md'),
                TextColumn::make('tahap_label')
                    ->label('Tahap')
                    ->state(fn (TindakLanjutPoin $record): string => $record->tahap->label()),
                TextColumn::make('total_saat_tercapai')
                    ->label('Total saat tercapai')
                    ->visibleFrom('md'),
                TextColumn::make('tercapai_pada')
                    ->label('Tercapai')
                    ->date('d M Y')
                    ->visibleFrom('md'),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->state(fn (TindakLanjutPoin $record): string => $record->status->label())
                    ->color(fn (string $state): string => match ($state) {
                        StatusTindakLanjut::Menunggu->label() => 'warning',
                        StatusTindakLanjut::Selesai->label() => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('tanggal_tindakan')
                    ->label('Tanggal tindakan')
                    ->date('d M Y')
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('hasil')
                    ->label('Hasil')
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('md'),
                TextColumn::make('nomor_surat')
                    ->label('Nomor surat')
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('penangan.name')
                    ->label('Ditangani oleh')
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('alasan_gugur')
                    ->label('Alasan gugur')
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('md'),
            ])
            ->emptyStateHeading('Tidak ada tindak lanjut')
            ->emptyStateDescription('Tindak lanjut muncul otomatis saat total poin pelanggaran seorang siswa mencapai tahap tata tertib.')
            ->recordActions([
                Action::make('cetakSurat')
                    ->label('Cetak surat')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->color('gray')
                    ->visible(fn (TindakLanjutPoin $record): bool => $record->status !== StatusTindakLanjut::Gugur)
                    ->modalHeading(fn (TindakLanjutPoin $record): string => "Cetak surat {$record->tahap->label()}")
                    ->modalDescription('Nomor surat hanya dipakai untuk surat ini dan tidak disimpan.')
                    ->modalSubmitActionLabel('Unduh PDF')
                    ->fillForm(fn (TindakLanjutPoin $record): array => ['nomor_surat' => $record->nomor_surat])
                    ->schema([
                        TextInput::make('nomor_surat')
                            ->label('Nomor surat')
                            ->required()
                            ->maxLength(SuratTindakLanjut::BATAS_NOMOR_SURAT),
                        TextInput::make('hari')
                            ->label('Hari pertemuan')
                            ->placeholder('Senin')
                            ->visible(fn (TindakLanjutPoin $record): bool => self::suratMemanggilOrangTua($record))
                            ->required()
                            ->maxLength(SuratTindakLanjut::BATAS_HARI),
                        DatePicker::make('tanggal')
                            ->label('Tanggal pertemuan')
                            ->visible(fn (TindakLanjutPoin $record): bool => self::suratMemanggilOrangTua($record))
                            ->required(),
                        TextInput::make('pukul')
                            ->label('Pukul')
                            ->placeholder('08.00 WITA')
                            ->visible(fn (TindakLanjutPoin $record): bool => self::suratMemanggilOrangTua($record))
                            ->required()
                            ->maxLength(SuratTindakLanjut::BATAS_PUKUL),
                        TextInput::make('tempat')
                            ->label('Tempat')
                            ->visible(fn (TindakLanjutPoin $record): bool => self::suratMemanggilOrangTua($record))
                            ->required()
                            ->maxLength(SuratTindakLanjut::BATAS_TEMPAT),
                    ])
                    ->action(function (TindakLanjutPoin $record, array $data, Action $action): ?StreamedResponse {
                        try {
                            $surat = app(SuratTindakLanjut::class)->buat(self::pelaku(), (int) $record->getKey(), $data);
                        } catch (AuthorizationException $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return null;
                        } catch (ValidationException $exception) {
                            $galatIsian = array_intersect_key($exception->errors(), array_flip(['nomor_surat', 'hari', 'tanggal', 'pukul', 'tempat']));

                            if ($galatIsian !== []) {
                                throw GalatValidasi::prefix(ValidationException::withMessages($galatIsian), 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                            }

                            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

                            return null;
                        } catch (Throwable $exception) {
                            report($exception);
                            Notification::make()->danger()->title('Surat belum bisa dicetak karena PDF gagal dibuat. Coba lagi; kalau tetap gagal, hubungi admin.')->send();

                            return null;
                        }

                        return response()->streamDownload(function () use ($surat): void {
                            echo $surat['isi'];
                        }, $surat['nama_file'], ['Content-Type' => 'application/pdf']);
                    }),
                Action::make('selesaikan')
                    ->label('Selesaikan')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->modalDescription(fn (TindakLanjutPoin $record): string => "{$record->tahap->label()}: {$record->tahap->tindakan()}.")
                    ->visible(fn (TindakLanjutPoin $record): bool => $record->status === StatusTindakLanjut::Menunggu)
                    ->fillForm(fn (): array => ['tanggal_tindakan' => app(WaktuSekolah::class)->hariIni()])
                    ->schema([
                        DatePicker::make('tanggal_tindakan')
                            ->label('Tanggal tindakan')
                            ->maxDate(fn (): string => app(WaktuSekolah::class)->hariIni())
                            ->required(),
                        Textarea::make('hasil')
                            ->label('Hasil')
                            ->rows(3)
                            ->required()
                            ->maxLength(2000),
                        Textarea::make('catatan')
                            ->label('Catatan')
                            ->rows(2)
                            ->maxLength(2000),
                        TextInput::make('nomor_surat')
                            ->label('Nomor surat')
                            ->maxLength(100),
                    ])
                    ->action(function (TindakLanjutPoin $record, array $data, Action $action): void {
                        try {
                            app(TindakLanjutService::class)->selesaikan(self::pelaku(), $record, $data);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        }

                        Notification::make()->success()->title('Tindak lanjut diselesaikan')->send();
                    }),
            ]);
    }

    /**
     * Apakah surat untuk tahap baris ini memanggil orang tua/wali, jadi
     * butuh hari, tanggal, pukul, dan tempat pertemuan.
     */
    private static function suratMemanggilOrangTua(TindakLanjutPoin $record): bool
    {
        return in_array($record->tahap->value, SuratTindakLanjut::TAHAP_PANGGILAN, true);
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
