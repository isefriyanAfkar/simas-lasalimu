<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanHalamanDepan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\HalamanDepan\Services\FotoHalamanDepan;
use App\Domains\HalamanDepan\Services\PengaturanHalamanDepanService;
use App\Filament\Support\GalatValidasi;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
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
 * Isi halaman depan publik, untuk operator dan super admin. Simpan lewat
 * PengaturanHalamanDepanService; foto tidak disimpan oleh form
 * (storeFiles(false)), sehingga berkas asli tidak pernah masuk folder publik.
 * Isian Pengaturan Sekolah hanya ditampilkan. Dikecualikan dari izin halaman
 * Shield; aksesnya izin Update:PengaturanHalamanDepan.
 */
class KelolaHalamanDepan extends SettingsPage
{
    private const string PETUNJUK_FOTO = 'Pastikan orang di dalam foto setuju fotonya tampil di internet. JPG, PNG, atau WebP, paling besar 15 MB dan 25 megapiksel.';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?int $navigationSort = 60;

    protected static string $settings = PengaturanHalamanDepan::class;

    protected static ?string $navigationLabel = 'Halaman Depan';

    protected static ?string $title = 'Halaman Depan';

    protected static ?string $slug = 'pengaturan-halaman-depan';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && app(PengaturanHalamanDepanService::class)->bolehMengelola($user);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Sedang tidak tampil di halaman depan')
                ->columnSpanFull()
                ->visible(fn (): bool => $this->bagianTersembunyi() !== [])
                ->schema(fn (): array => array_map(
                    fn (string $baris): Text => Text::make($baris),
                    $this->bagianTersembunyi(),
                )),
            Text::make('Mesin pencari belum diizinkan di server ini.')
                ->color('warning')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->columnSpanFull()
                ->visible(fn (): bool => ! config('simas.izinkan_mesin_pencari')),
            $this->bagianSlide(1),
            $this->bagianSlide(2),
            $this->bagianSlide(3),
            Section::make('Sambutan kepala sekolah')
                ->description('Teks dan foto sambutan masing-masing disembunyikan bila kepala sekolah berganti sesudah isian itu terakhir diubah.')
                ->columnSpanFull()
                ->schema([
                    Textarea::make('sambutan_teks')->label('Teks sambutan')->rows(8)->maxLength(2000),
                    $this->foto('sambutan_foto', 'Foto sambutan', 'Foto tegak.'),
                ]),
            Section::make('Pendaftaran siswa baru')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    Toggle::make('pendaftaran_diaktifkan')->label('Tampilkan pendaftaran')->columnSpanFull(),
                    DatePicker::make('pendaftaran_tanggal_mulai')->label('Tanggal mulai')->native(false)->displayFormat('d/m/Y'),
                    DatePicker::make('pendaftaran_tanggal_selesai')->label('Tanggal selesai')->native(false)->displayFormat('d/m/Y'),
                    Textarea::make('pendaftaran_keterangan')->label('Keterangan')->rows(5)->maxLength(1000)->columnSpanFull(),
                    TextInput::make('pendaftaran_tautan')->label('Tautan informasi')->maxLength(2048)->columnSpanFull(),
                    $this->foto('pendaftaran_foto', 'Foto pendaftaran'),
                    TextInput::make('pendaftaran_foto_keterangan')->label('Keterangan foto')->maxLength(150),
                ]),
            Section::make('Kontak dan peta')
                ->columnSpanFull()
                ->schema([
                    TextInput::make('whatsapp')
                        ->label('Nomor WhatsApp')
                        ->tel()
                        ->maxLength(20)
                        ->helperText('Pakai nomor milik sekolah. Nomor ini tampil untuk umum.'),
                    Textarea::make('jam_layanan')->label('Jam layanan')->rows(3)->maxLength(150),
                    TextInput::make('tautan_peta')
                        ->label('Tautan Google Maps')
                        ->maxLength(2048)
                        ->helperText('Salin lewat tombol Bagikan di Google Maps, misalnya https://maps.app.goo.gl/…'),
                ]),
            Section::make('Dari Pengaturan Sekolah')
                ->description('Ikut tampil di halaman depan. Diubah super admin di Pengaturan Sekolah.')
                ->columnSpanFull()
                ->schema(fn (): array => $this->isianSekolah()),
        ]);
    }

    public function save(): void
    {
        if (! $this->canEdit()) {
            return;
        }

        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            app(PengaturanHalamanDepanService::class)->simpan($pelaku, $this->form->getState());
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }

        $this->rememberData();
        $this->getSavedNotification()?->send();

        if ($redirectUrl = $this->getRedirectUrl()) {
            $this->redirect($redirectUrl, navigate: FilamentView::hasSpaMode($redirectUrl));
        }
    }

    /**
     * Dimuat ulang sesudah simpan, supaya isian foto memuat berkas yang
     * tersimpan dan daftar yang tidak tampil diperbarui.
     */
    #[Unexposed]
    public function getRedirectUrl(): ?string
    {
        return static::getUrl();
    }

    /**
     * @return list<string>
     */
    private function bagianTersembunyi(): array
    {
        return app(PengaturanHalamanDepanService::class)->bagianTersembunyi();
    }

    private function bagianSlide(int $slide): Section
    {
        $bertombol = in_array($slide, PengaturanHalamanDepanService::SLIDE_BERTOMBOL, true);

        return Section::make("Slide {$slide}")
            ->columnSpanFull()
            ->collapsible()
            ->columns(2)
            ->schema([
                TextInput::make("slide{$slide}_judul")->label('Judul')->maxLength(80)->columnSpanFull()
                    ->helperText($bertombol
                        ? 'Slide tanpa judul tidak tampil.'
                        : 'Bila slide ini kosong, nama sekolah yang tampil sebagai judul. Tombolnya diatur otomatis.'),
                Textarea::make("slide{$slide}_teks")->label('Teks')->rows(2)->maxLength(200)->columnSpanFull(),
                $this->foto("slide{$slide}_foto", 'Foto'),
                TextInput::make("slide{$slide}_foto_keterangan")->label('Keterangan foto')->maxLength(150)
                    ->helperText('Wajib bila ada foto; dibacakan bagi pengunjung yang tidak melihat foto.'),
                ...($bertombol ? [
                    TextInput::make("slide{$slide}_tombol_teks")->label('Tulisan tombol')->maxLength(30),
                    TextInput::make("slide{$slide}_tombol_tautan")->label('Tautan tombol')->maxLength(2048),
                ] : []),
            ]);
    }

    private function foto(string $isian, string $label, string $arah = 'Foto mendatar.'): FileUpload
    {
        return FileUpload::make($isian)
            ->label($label)
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->maxSize(15360)
            ->disk(FotoHalamanDepan::DISK)
            ->visibility('public')
            ->storeFiles(false)
            ->helperText($arah.' '.self::PETUNJUK_FOTO);
    }

    /**
     * @return list<Text>
     */
    private function isianSekolah(): array
    {
        $sekolah = app(PengaturanSekolah::class);

        $baris = [
            'Nama sekolah' => $sekolah->nama_sekolah,
            'Alamat' => $sekolah->alamat,
            'Telepon' => $sekolah->telepon,
            'Email' => $sekolah->email,
            'Kepala sekolah' => app(PengaturanHalamanDepanService::class)->sambutan()['nama_kepala_sekolah'],
        ];

        return array_map(
            fn (string $label, ?string $isi): Text => Text::make($label.': '.($isi ?: 'belum diisi')),
            array_keys($baris),
            array_values($baris),
        );
    }
}
