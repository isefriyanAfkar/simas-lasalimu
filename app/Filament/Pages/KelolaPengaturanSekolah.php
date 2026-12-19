<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Enums\ZonaWaktu;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Pengaturan sekolah dan pengaturan cetak (kepala sekolah, tempat tanda
 * tangan, baris kop, logo instansi), hanya super_admin. Simpan lewat
 * PengaturanSekolahService, bukan fill()->save() bawaan plugin; pilihan
 * kepala sekolah lewat PengaturanSekolahService::opsiKepalaSekolah, dengan
 * peringatan kalau kepala sekolah tersimpan sudah tidak aktif
 * (kepalaSekolahTidakAktif).
 * Dikecualikan dari Shield di config/filament-shield.php, jadi tidak ada
 * izin yang bisa diberikan untuknya.
 */
class KelolaPengaturanSekolah extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?int $navigationSort = 10;

    protected static string $settings = PengaturanSekolah::class;

    protected static ?string $navigationLabel = 'Pengaturan Sekolah';

    protected static ?string $title = 'Pengaturan Sekolah';

    protected static ?string $slug = 'pengaturan-sekolah';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('nama_sekolah')
                    ->label('Nama sekolah')
                    ->required()
                    ->maxLength(255),
                TextInput::make('npsn')
                    ->label('NPSN')
                    ->regex('/^\d{8}$/')
                    ->validationMessages(['regex' => 'NPSN harus terdiri dari tepat 8 digit angka.'])
                    ->length(8),
                Select::make('jenjang')
                    ->label('Jenjang')
                    ->options(Jenjang::options()),
                Select::make('zona_waktu')
                    ->label('Zona waktu')
                    ->options(ZonaWaktu::options())
                    ->selectablePlaceholder(false)
                    ->required()
                    ->helperText('Dipakai untuk tanggal hari ini, jam presensi, dan jadwal tugas. Waktu yang sudah tercatat tidak dikonversi, jadi setelah zona diganti, waktu lama tampil seperti saat ditulis.'),
                TextInput::make('telepon')
                    ->label('Telepon')
                    ->tel()
                    ->maxLength(30),
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->maxLength(255),
                Textarea::make('alamat')
                    ->label('Alamat')
                    ->maxLength(1000)
                    ->columnSpanFull(),
                FileUpload::make('logo')
                    ->label('Logo')
                    ->image()
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                    ->maxSize(1024)
                    ->disk(PengaturanSekolahService::LOGO_DISK)
                    ->directory(PengaturanSekolahService::LOGO_DIRECTORY)
                    ->visibility('public')
                    ->helperText('PNG, JPG, atau WebP, maksimal 1 MB.'),
                Section::make('Cetak')
                    ->description('Dipakai pada dokumen cetak seperti roster: kop, tempat, dan tanda tangan kepala sekolah.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Text::make('Kepala sekolah yang tersimpan sudah tidak aktif. Pilih kepala sekolah baru.')
                            ->color('warning')
                            ->icon(Heroicon::OutlinedExclamationTriangle)
                            ->columnSpanFull()
                            ->visible(fn (): bool => app(PengaturanSekolahService::class)->kepalaSekolahTidakAktif()),
                        Select::make('kepala_sekolah_ptk_id')
                            ->label('Kepala sekolah')
                            ->options(fn (): array => app(PengaturanSekolahService::class)->opsiKepalaSekolah())
                            ->searchable()
                            ->helperText('Nama bergelar dan NIP diambil dari data guru dan staf.'),
                        Select::make('pembina_kesiswaan_ptk_id')
                            ->label('Pembina Kesiswaan')
                            ->options(fn (): array => app(PengaturanSekolahService::class)->opsiPembinaKesiswaan())
                            ->searchable()
                            ->helperText('Guru aktif yang membina kesiswaan; dipakai untuk hak E-POIN. Boleh dikosongkan.'),
                        Select::make('petugas_persuratan_ptk_ids')
                            ->label('Petugas Persuratan')
                            ->multiple()
                            ->options(fn (): array => app(PengaturanSekolahService::class)->opsiPetugasPersuratan())
                            ->searchable()
                            ->helperText('PTK aktif (guru atau tendik) yang menyusun surat keluar dan mencatat surat masuk. Boleh lebih dari satu; boleh dikosongkan.'),
                        TextInput::make('tempat_tanda_tangan')
                            ->label('Tempat tanda tangan')
                            ->placeholder('Nama kota atau kecamatan')
                            ->maxLength(100),
                        Repeater::make('kop_instansi')
                            ->label('Baris kop instansi')
                            ->simple(TextInput::make('baris')->maxLength(150)->required())
                            ->defaultItems(0)
                            ->maxItems(PengaturanSekolahService::BARIS_KOP_MAKS)
                            ->addActionLabel('Tambah baris')
                            ->helperText('Isi baris instansi di atas nama sekolah, misalnya PEMERINTAH PROVINSI ... dan DINAS PENDIDIKAN .... Nama dan alamat sekolah dicetak otomatis, jangan ditulis di sini.'),
                        FileUpload::make('logo_instansi')
                            ->label('Logo instansi')
                            ->image()
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                            ->maxSize(1024)
                            ->disk(PengaturanSekolahService::LOGO_DISK)
                            ->directory(PengaturanSekolahService::LOGO_INSTANSI_DIRECTORY)
                            ->visibility('public')
                            ->helperText('Opsional, tampil di kiri kop; logo sekolah di kanan. PNG, JPG, atau WebP, maksimal 1 MB.'),
                    ]),
            ]);
    }

    /**
     * Same flow as the parent, but the write goes through the Service so the
     * rules, the activity log and the old-logo cleanup always apply.
     */
    public function save(): void
    {
        if (! $this->canEdit()) {
            return;
        }

        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        $data = $this->form->getState();

        try {
            app(PengaturanSekolahService::class)->simpan($pelaku, $data);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())
                    ->mapWithKeys(fn (array $messages, string $field): array => ["data.{$field}" => $messages])
                    ->all(),
            );
        }

        $this->rememberData();
        $this->getSavedNotification()?->send();

        if ($redirectUrl = $this->getRedirectUrl()) {
            $this->redirect($redirectUrl, navigate: FilamentView::hasSpaMode($redirectUrl));
        }
    }

    /**
     * Reload after saving, so the panel brand (name and logo) shows the new values.
     */
    #[Unexposed]
    public function getRedirectUrl(): ?string
    {
        return static::getUrl();
    }
}
