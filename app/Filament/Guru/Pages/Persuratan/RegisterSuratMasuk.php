<?php

namespace App\Filament\Guru\Pages\Persuratan;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Persuratan\Models\SuratMasuk;
use App\Domains\Persuratan\Services\PetugasPersuratan;
use App\Domains\Persuratan\Services\RegisterSuratMasuk as PembacaRegisterSuratMasuk;
use App\Domains\Persuratan\Services\SuratMasukService;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\TabelRegisterSuratMasuk;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * Surat Masuk di panel guru (/guru/surat-masuk). Register dibuka bagi yang
 * boleh melihatnya (PetugasPersuratan::bolehMelihatRegister: petugas, guru
 * maupun tendik, dan kepala sekolah yang menjabat; bukan izin Shield).
 * Halaman ini bertanda TerbukaBagiPetugasPersuratan karena menjaga
 * aksesnya sendiri. Hanya Petugas Persuratan yang melihat aksi tulis;
 * kepala sekolah hanya membaca. Hak tulis dijaga ulang SuratMasukService.
 *
 * Aksi (hanya memanggil SuratMasukService):
 * - Catat surat masuk (header): formulir isian dan pindaian opsional.
 *   Pindaian diunggah ke disk privat folder pindaian-surat-masuk/{tahun}
 *   lalu path-nya diserahkan ke Service, yang memeriksa ulang isi, ukuran
 *   (5 MB), dan letak berkasnya. Galat isian tampil di kolomnya; berkas
 *   yang tersimpan tetapi tidak jadi dipakai dibuang kembali.
 * - Koreksi: ubah isian (bukan pindaian); nomor agenda tidak berubah.
 * - Ganti pindaian dan Lepas pindaian.
 * - Batalkan: alasan wajib; nomor agenda tetap terpakai.
 * - Lihat pindaian: rute berizin surat-masuk.pindaian di tab baru.
 *   Pindaian yang sedang diunggah di formulir hanya tampil sebagai nama
 *   berkas; pratinjaunya baru lewat rute berizin sesudah tersimpan.
 */
class RegisterSuratMasuk extends Page implements HasTable, TerbukaBagiPetugasPersuratan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?int $navigationSort = 83;

    protected static ?string $navigationLabel = 'Surat Masuk';

    protected static ?string $title = 'Surat Masuk';

    protected static ?string $slug = 'surat-masuk';

    /**
     * Kolom formulir isian; galat Service pada kolom ini tampil di kolom.
     *
     * @var list<string>
     */
    private const array KOLOM_FORM = [
        'tanggal_terima', 'nomor_surat', 'tanggal_surat', 'instansi_pengirim', 'hal', 'sifat',
        'pengantar_nama', 'pengantar_hp', 'nomor_paket', 'penerima_nama', 'pindaian', 'alasan_batal',
    ];

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return $pengguna !== null && app(PetugasPersuratan::class)->bolehMelihatRegister($pengguna);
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
                ->label('Catat surat masuk')
                ->icon(Heroicon::OutlinedPlus)
                ->visible(fn (): bool => self::bolehMenulis())
                ->modalHeading('Catat surat masuk')
                ->modalDescription('Nomor agenda diberikan otomatis saat disimpan. Pindaian boleh menyusul.')
                ->modalSubmitActionLabel('Simpan')
                ->fillForm(['sifat' => 'biasa', 'tanggal_terima' => app(WaktuSekolah::class)->hariIni()])
                ->schema([
                    ...self::skemaIsian(),
                    self::unggahPindaian(fn (Get $get): int => self::tahunDari($get('tanggal_terima')))->helperText(self::bantuanPindaian()),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->simpan($action, 'Surat masuk dicatat', fn (User $pelaku) => app(SuratMasukService::class)->catat($pelaku, $data), self::pathUnggahan($data));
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
        $register = app(PembacaRegisterSuratMasuk::class);

        return TabelRegisterSuratMasuk::atur($table, [
            Action::make('koreksi')
                ->label('Koreksi')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->color('gray')
                ->visible(fn (SuratMasuk $record): bool => self::bolehMenulis() && $register->bolehDiubah($record))
                ->modalHeading('Koreksi surat masuk')
                ->modalDescription('Nomor agenda tidak berubah. Koreksi tercatat di log aktivitas.')
                ->modalSubmitActionLabel('Simpan')
                ->fillForm(fn (SuratMasuk $record): array => $register->isianForm($record))
                ->schema(self::skemaIsian())
                ->action(function (SuratMasuk $record, array $data, Action $action): void {
                    $this->simpan($action, 'Surat masuk dikoreksi', fn (User $pelaku) => app(SuratMasukService::class)->koreksi($pelaku, $record, $data));
                }),
            Action::make('gantiPindaian')
                ->label('Ganti pindaian')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('gray')
                ->visible(fn (SuratMasuk $record): bool => self::bolehMenulis() && $register->bolehDiubah($record))
                ->modalHeading('Ganti pindaian')
                ->modalSubmitActionLabel('Simpan')
                ->schema(fn (SuratMasuk $record): array => [
                    self::unggahPindaian(fn (): int => $record->tahun)->required()->helperText(self::bantuanPindaian()),
                ])
                ->action(function (SuratMasuk $record, array $data, Action $action): void {
                    $path = self::pathUnggahan($data);

                    $this->simpan($action, 'Pindaian diganti', fn (User $pelaku) => app(SuratMasukService::class)->gantiPindaian($pelaku, $record, $path), $path);
                }),
            Action::make('lepasPindaian')
                ->label('Lepas pindaian')
                ->icon(Heroicon::OutlinedXMark)
                ->color('gray')
                ->visible(fn (SuratMasuk $record): bool => self::bolehMenulis() && $register->bolehDiubah($record) && $register->adaPindaian($record))
                ->requiresConfirmation()
                ->modalHeading('Lepas pindaian')
                ->modalDescription('Berkas pindaian dihapus dari penyimpanan. Isian surat tidak berubah.')
                ->modalSubmitActionLabel('Lepas')
                ->action(function (SuratMasuk $record, Action $action): void {
                    $this->simpan($action, 'Pindaian dilepas', fn (User $pelaku) => app(SuratMasukService::class)->gantiPindaian($pelaku, $record, null));
                }),
            Action::make('batal')
                ->label('Batalkan')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->visible(fn (SuratMasuk $record): bool => self::bolehMenulis() && $register->bolehDiubah($record))
                ->modalHeading('Batalkan surat masuk')
                ->modalDescription('Dipakai bila salah catat. Surat tidak dihapus dan nomor agendanya tidak dipakai ulang.')
                ->modalSubmitActionLabel('Batalkan surat')
                ->schema([
                    Textarea::make('alasan_batal')
                        ->label('Alasan pembatalan')
                        ->rows(3)
                        ->required()
                        ->maxLength(SuratMasukService::BATAS_ALASAN),
                ])
                ->action(function (SuratMasuk $record, array $data, Action $action): void {
                    $this->simpan($action, 'Surat masuk dibatalkan', fn (User $pelaku) => app(SuratMasukService::class)->batal($pelaku, $record, (string) $data['alasan_batal']));
                }),
        ]);
    }

    /**
     * @return list<DatePicker|Select|TextInput>
     */
    private static function skemaIsian(): array
    {
        return [
            DatePicker::make('tanggal_terima')
                ->label('Tanggal terima')
                ->required(),
            TextInput::make('nomor_surat')
                ->label('Nomor surat')
                ->required()
                ->maxLength(100),
            DatePicker::make('tanggal_surat')
                ->label('Tanggal surat')
                ->required(),
            TextInput::make('instansi_pengirim')
                ->label('Instansi pengirim')
                ->required()
                ->maxLength(200),
            TextInput::make('hal')
                ->label('Hal')
                ->required()
                ->maxLength(255),
            Select::make('sifat')
                ->label('Sifat')
                ->options(fn (): array => app(PembacaRegisterSuratMasuk::class)->pilihanSifat())
                ->required()
                ->selectablePlaceholder(false),
            TextInput::make('pengantar_nama')
                ->label('Nama pengantar')
                ->maxLength(100),
            TextInput::make('pengantar_hp')
                ->label('HP pengantar')
                ->helperText('Angka saja, boleh diawali +.')
                ->tel()
                ->maxLength(20),
            TextInput::make('nomor_paket')
                ->label('Nomor paket')
                ->maxLength(60),
            TextInput::make('penerima_nama')
                ->label('Diterima oleh')
                ->maxLength(100),
        ];
    }

    /**
     * Unggahan pindaian ke disk privat; berkas disimpan dengan nama acak
     * (uuid) di folder tahun, tanpa URL publik dan tanpa tautan unduh.
     *
     * @param  Closure(Get): int|Closure(): int  $tahun
     */
    private static function unggahPindaian(Closure $tahun): FileUpload
    {
        return FileUpload::make('pindaian')
            ->label('Pindaian')
            ->disk(SuratMasukService::DISK)
            ->directory(fn (Get $get): string => app(SuratMasukService::class)->folderUntukTahun($tahun($get)))
            ->visibility('private')
            ->acceptedFileTypes(SuratMasukService::PINDAIAN_MIME)
            ->maxSize(SuratMasukService::PINDAIAN_MAKS_KB)
            ->getUploadedFileNameForStorageUsing(fn (TemporaryUploadedFile $file): string => Str::uuid()->toString().'.'.($file->guessExtension() ?? 'bin'))
            ->openable(false)
            ->downloadable(false)
            ->validationMessages(['max' => 'Pindaian terlalu besar. Paling besar 5 MB.']);
    }

    private static function bantuanPindaian(): string
    {
        return 'PDF, JPG, atau PNG, paling besar 5 MB.';
    }

    /**
     * Tahun folder unggahan: tahun tanggal terima bila sah, jika tidak
     * tahun sekolah hari ini.
     */
    private static function tahunDari(mixed $tanggal): int
    {
        try {
            if (is_string($tanggal) && $tanggal !== '') {
                return CarbonImmutable::parse($tanggal)->year;
            }
        } catch (Throwable) {
            // jatuh ke tahun hari ini
        }

        return app(WaktuSekolah::class)->sekarang()->year;
    }

    /**
     * Menjalankan penulisan lewat Service: galat pada kolom formulir tampil
     * di kolom itu, penolakan lain (hak, surat sudah batal) sebagai
     * notifikasi. $unggahan adalah berkas yang baru diunggah formulir; bila
     * penulisan gagal, berkas itu dibuang lewat Service.
     *
     * @param  callable(User): mixed  $kerja
     */
    private function simpan(Action $action, string $pesanBerhasil, callable $kerja, ?string $unggahan = null): void
    {
        try {
            $kerja(self::pelaku());
        } catch (AuthorizationException $exception) {
            app(SuratMasukService::class)->buangUnggahanTakTerpakai($unggahan);
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
            app(SuratMasukService::class)->buangUnggahanTakTerpakai($unggahan);
            $galatKolom = array_intersect_key($exception->errors(), array_flip(self::KOLOM_FORM));

            if ($galatKolom !== []) {
                throw GalatValidasi::prefix(ValidationException::withMessages($galatKolom), 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
            }

            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

            return;
        }

        Notification::make()->success()->title($pesanBerhasil)->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function pathUnggahan(array $data): ?string
    {
        return is_string($data['pindaian'] ?? null) && $data['pindaian'] !== '' ? $data['pindaian'] : null;
    }

    private static function bolehMenulis(): bool
    {
        $pengguna = self::pengguna();

        return $pengguna !== null && app(PembacaRegisterSuratMasuk::class)->bolehMenulis($pengguna);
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
