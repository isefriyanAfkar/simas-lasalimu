<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Attendance\Enums\JenisPermohonan;
use App\Domains\Attendance\Enums\PemeriksaanPermohonan;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Services\BuktiPermohonan;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Attendance\Services\RencanaHariBatal;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\KhususGuru;
use App\Filament\Support\TampilanPermohonan;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Izin dan sakit siswa di panel guru (/guru/izin-siswa): hanya wali kelas
 * aktif. Daftar permohonan siswa rombelnya (status tiap tanggal, hasil
 * pemeriksaan operator, dan alasan penolakan), aksi Catat, Masuk lebih cepat,
 * dan Batalkan. Semua aturan ada di PermohonanPresensiService; halaman ini
 * hanya menampilkan dan meneruskan. Dibuka dari HP, jadi tiap permohonan
 * ditampilkan sebagai satu kartu.
 */
class IzinSiswa extends Page implements HasTable
{
    use InteractsWithTable;
    use KhususGuru;

    protected string $view = 'filament.guru.pages.izin-siswa';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static ?int $navigationSort = 25;

    protected static ?string $navigationLabel = 'Izin Siswa';

    protected static ?string $title = 'Izin Siswa';

    protected static ?string $slug = 'izin-siswa';

    public static function canAccess(): bool
    {
        $pengguna = Filament::auth()->user();

        return static::penggunaAdalahGuruAktif() && $pengguna instanceof User && app(PermohonanPresensiService::class)->rombelWali($pengguna) !== [];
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
                ->label('Catat izin/sakit')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Catat izin atau sakit')
                ->modalDescription('Berlaku sejak disimpan, lalu diperiksa operator.')
                ->modalSubmitActionLabel('Simpan')
                ->schema([
                    Select::make('siswa_id')
                        ->label('Siswa')
                        ->searchable()
                        ->options(fn (): array => app(PermohonanPresensiService::class)->pilihanSiswaWali(self::pelaku()))
                        ->required(),
                    ToggleButtons::make('jenis')
                        ->label('Jenis')
                        ->options([JenisPermohonan::Izin->value => JenisPermohonan::Izin->label(), JenisPermohonan::Sakit->value => JenisPermohonan::Sakit->label()])
                        ->inline()
                        ->required(),
                    DatePicker::make('tanggal_mulai')
                        ->label('Mulai tanggal')
                        ->default(fn (): string => app(WaktuSekolah::class)->hariIni())
                        ->required(),
                    DatePicker::make('tanggal_selesai')
                        ->label('Sampai tanggal')
                        ->helperText('Sama dengan tanggal mulai bila hanya satu hari.')
                        ->default(fn (): string => app(WaktuSekolah::class)->hariIni())
                        ->required(),
                    Textarea::make('alasan')
                        ->label('Alasan')
                        ->rows(3)
                        ->required()
                        ->maxLength(500),
                    FileUpload::make('bukti')
                        ->label('Bukti (tidak wajib)')
                        ->helperText('JPG, PNG, atau PDF, paling besar 5 MB. Foto HEIC dari iPhone tidak diterima: ubah Pengaturan > Kamera > Format ke "Paling Kompatibel".')
                        ->disk(BuktiPermohonan::DISK)
                        ->directory(fn (): string => app(BuktiPermohonan::class)->folderUntukTahun(app(WaktuSekolah::class)->sekarang()->year))
                        ->visibility('private')
                        ->acceptedFileTypes(BuktiPermohonan::MIME)
                        ->maxSize(BuktiPermohonan::MAKS_KB)
                        ->getUploadedFileNameForStorageUsing(fn (TemporaryUploadedFile $file): string => Str::uuid()->toString().'.'.($file->guessExtension() ?? 'bin'))
                        ->openable(false)
                        ->downloadable(false)
                        ->validationMessages(['max' => 'Bukti terlalu besar. Paling besar 5 MB.']),
                ])
                ->action(function (array $data, Action $action): void {
                    try {
                        $permohonan = app(PermohonanPresensiService::class)->catat(self::pelaku(), $data);
                    } catch (ValidationException $exception) {
                        // Unggahan dibiarkan: formulir masih menunjuknya, supaya bisa dikirim ulang.
                        throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                    } catch (AuthorizationException $exception) {
                        app(BuktiPermohonan::class)->buangTakTerpakai(is_string($data['bukti'] ?? null) ? $data['bukti'] : null);
                        Notification::make()->danger()->title($exception->getMessage())->send();

                        return;
                    }

                    self::beritahuPencatatan($permohonan);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(PermohonanPresensiService::class)->queryUntukWali(self::pelaku())->with(['siswa.user', 'hari']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tanggal_mulai')->orderByDesc('id'))
            ->columns([
                Stack::make([
                    TextColumn::make('siswa.user.name')
                        ->weight(FontWeight::Bold)
                        ->searchable(),
                    TextColumn::make('ringkasan')
                        ->state(fn (PermohonanPresensi $record): string => "{$record->jenis->label()} · ".TampilanPermohonan::rentang($record))
                        ->wrap(),
                    TextColumn::make('pemeriksaan')
                        ->badge()
                        ->formatStateUsing(fn (PemeriksaanPermohonan $state): string => $state->label())
                        ->color(fn (PemeriksaanPermohonan $state): string => match ($state) {
                            PemeriksaanPermohonan::BelumDiperiksa => 'warning',
                            PemeriksaanPermohonan::Dikonfirmasi => 'success',
                            PemeriksaanPermohonan::Ditolak => 'danger',
                        }),
                    TextColumn::make('alasan')
                        ->wrap(),
                    TextColumn::make('alasan_penolakan')
                        ->formatStateUsing(fn (string $state): string => "Alasan ditolak: {$state}")
                        ->color('danger')
                        ->wrap(),
                    TextColumn::make('status_tanggal')
                        ->state(fn (PermohonanPresensi $record): array => TampilanPermohonan::barisHari($record))
                        ->listWithLineBreaks()
                        ->wrap(),
                ])->space(2),
            ])
            ->emptyStateHeading('Belum ada permohonan')
            ->emptyStateDescription('Izin dan sakit yang Anda catat muncul di sini.')
            ->recordActions([
                Action::make('bukti')
                    ->label('Lihat bukti')
                    ->icon(Heroicon::OutlinedPaperClip)
                    ->visible(fn (PermohonanPresensi $record): bool => $record->bukti_path !== null)
                    ->url(fn (PermohonanPresensi $record): string => route('permohonan.bukti', $record))
                    ->openUrlInNewTab(),
                Action::make('masukLebihCepat')
                    ->label('Masuk lebih cepat')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('warning')
                    ->visible(fn (PermohonanPresensi $record): bool => $record->dibatalkan_pada === null)
                    ->modalHeading(fn (PermohonanPresensi $record): string => "{$record->siswa?->user->name} masuk lebih cepat")
                    ->modalDescription('Izin dibatalkan mulai tanggal siswa masuk. Pilih tanggalnya, lalu periksa hasilnya.')
                    ->modalSubmitActionLabel('Ya, pendekkan')
                    ->schema([
                        DatePicker::make('tanggal_masuk')
                            ->label('Tanggal siswa masuk')
                            ->required()
                            ->live()
                            ->minDate(fn (PermohonanPresensi $record): string => $record->tanggal_mulai->toDateString())
                            ->maxDate(fn (PermohonanPresensi $record): string => $record->tanggal_selesai->toDateString())
                            ->default(fn (PermohonanPresensi $record): string => self::tanggalMasukBawaan($record)),
                        TextEntry::make('pratinjau')
                            ->label('Yang akan terjadi')
                            ->html()
                            ->state(fn (PermohonanPresensi $record, Get $get): string|HtmlString => is_string($get('tanggal_masuk')) && $get('tanggal_masuk') !== ''
                                ? self::pratinjau($record, substr($get('tanggal_masuk'), 0, 10))
                                : 'Pilih tanggal dulu.'),
                    ])
                    ->action(function (PermohonanPresensi $record, array $data, Action $action): void {
                        self::jalankanPembatalan(
                            fn (): array => app(PermohonanPresensiService::class)->pendekkan(self::pelaku(), $record, substr((string) $data['tanggal_masuk'], 0, 10)),
                            "{$record->jenis->label()} dipendekkan",
                            $action,
                        );
                    }),
                Action::make('batalkan')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (PermohonanPresensi $record): bool => $record->dibatalkan_pada === null)
                    ->requiresConfirmation()
                    ->modalHeading(fn (PermohonanPresensi $record): string => 'Batalkan '.mb_strtolower($record->jenis->label())." {$record->siswa?->user->name}?")
                    ->modalDescription(fn (PermohonanPresensi $record): string|HtmlString => self::pratinjau($record, null))
                    ->modalSubmitActionLabel('Ya, batalkan')
                    ->action(function (PermohonanPresensi $record, Action $action): void {
                        self::jalankanPembatalan(
                            fn (): array => app(PermohonanPresensiService::class)->batalkan(self::pelaku(), $record),
                            "{$record->jenis->label()} dibatalkan",
                            $action,
                        );
                    }),
            ]);
    }

    /**
     * Sesudah disimpan, sebutkan tanggal yang dilewati atau gagal beserta
     * sebabnya.
     */
    private static function beritahuPencatatan(PermohonanPresensi $permohonan): void
    {
        $hari = $permohonan->hari;
        $baris = [];

        foreach ([StatusPermohonanHari::Dilewati->value => 'Dilewati:', StatusPermohonanHari::Gagal->value => 'Gagal diterapkan (dicoba lagi otomatis):'] as $status => $judulBagian) {
            $bagian = $hari->filter(fn (PermohonanPresensiHari $satu): bool => $satu->status->value === $status);

            if ($bagian->isNotEmpty()) {
                $baris = [...$baris, $judulBagian, ...$bagian->map(fn (PermohonanPresensiHari $satu): string => TampilanPermohonan::tanggal($satu->tanggal)." — {$satu->alasan_lewat}")->values()->all()];
            }
        }

        $mendatang = $hari->where('status', StatusPermohonanHari::Menunggu)->count();
        $bersih = $baris === [];

        if ($mendatang > 0) {
            $baris[] = "{$mendatang} tanggal mendatang diterapkan pada harinya.";
        }

        $notifikasi = Notification::make()
            ->title("{$permohonan->jenis->label()} dicatat")
            ->body(TampilanPermohonan::gabung($baris === [] ? ['Semua tanggal diterapkan.'] : $baris)->toHtml());

        ($bersih ? $notifikasi->success() : $notifikasi->warning()->persistent())->send();
    }

    /**
     * Hasil tiap tanggal bila dibatalkan (atau dipendekkan mulai
     * $tanggalMasuk), atau pesan penolakan Service.
     */
    private static function pratinjau(PermohonanPresensi $permohonan, ?string $tanggalMasuk): string|HtmlString
    {
        try {
            $rencana = app(PermohonanPresensiService::class)->rencanaPembatalan(self::pelaku(), $permohonan, $tanggalMasuk);
        } catch (ValidationException $exception) {
            return (string) collect($exception->errors())->flatten()->first();
        } catch (AuthorizationException $exception) {
            return $exception->getMessage();
        }

        return $rencana === [] ? 'Tidak ada tanggal yang masih berlaku.' : TampilanPermohonan::gabung(TampilanPermohonan::barisRencana($rencana));
    }

    private static function tanggalMasukBawaan(PermohonanPresensi $permohonan): string
    {
        $hariIni = app(WaktuSekolah::class)->hariIni();

        return min(max($hariIni, $permohonan->tanggal_mulai->toDateString()), $permohonan->tanggal_selesai->toDateString());
    }

    /**
     * @param  Closure(): list<RencanaHariBatal>  $kerja
     */
    private static function jalankanPembatalan(Closure $kerja, string $judul, Action $action): void
    {
        try {
            $hasil = $kerja();
        } catch (ValidationException $exception) {
            if (array_key_exists('tanggal_masuk', $exception->errors())) {
                throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
            }

            Notification::make()->danger()->persistent()->title((string) collect($exception->errors())->flatten()->first())->send();

            return;
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->persistent()->title($exception->getMessage())->send();

            return;
        }

        Notification::make()
            ->success()
            ->persistent()
            ->title($judul)
            ->body(TampilanPermohonan::gabung(TampilanPermohonan::barisRencana($hasil))->toHtml())
            ->send();
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
