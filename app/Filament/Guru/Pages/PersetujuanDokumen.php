<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\KonfirmasiKataSandi;
use App\Domains\Foundation\Services\RingkasanDokumen;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\KhususGuru;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Persetujuan Dokumen di panel guru (/guru/persetujuan-dokumen), hanya untuk
 * kepala sekolah yang sedang menjabat (DokumenResmiService::akunKepalaSekolah;
 * bukan peran Spatie). Daftar kartu satu kolom yang nyaman di HP berisi
 * dokumen Menunggu (bawaan) dan Disetujui (untuk dicabut), dibaca lewat
 * DokumenResmiService::queryUntukKepalaSekolah; lencana menu menghitung yang
 * Menunggu. Setiap kartu memuat jenis, ringkasan aman (kolom publik jenis,
 * tanpa data pribadi), tanggal diajukan, dan penyusun.
 *
 * Aksi: Lihat PDF (rute dokumen.pdf di tab baru; rute itu mencatat sidik
 * pratinjau yang dibuka di sesi), Setujui (halaman tidak membawa sidik;
 * Service menolak bila PDF belum dibuka atau isi berubah sejak dibuka),
 * Tolak (catatan wajib), dan Cabut (alasan wajib). Setujui dan Cabut
 * didahului konfirmasi kata sandi bila konfirmasi 15 menit terakhir
 * sudah habis (KonfirmasiKataSandi). Tanpa persetujuan massal. Aksi hanya
 * memanggil Service; penolakan pada kolom formulir tampil di kolom itu,
 * penolakan lain sebagai notifikasi. Halaman guru tidak memakai izin Shield.
 */
class PersetujuanDokumen extends Page implements HasTable
{
    use InteractsWithTable;
    use KhususGuru;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 70;

    protected static ?string $navigationLabel = 'Persetujuan Dokumen';

    protected static ?string $title = 'Persetujuan Dokumen';

    protected static ?string $slug = 'persetujuan-dokumen';

    /**
     * Kolom formulir aksi; galat Service pada kolom ini tampil di kolom.
     *
     * @var list<string>
     */
    private const array KOLOM_FORM = ['kata_sandi', 'catatan', 'alasan'];

    /**
     * Ringkasan per dokumen untuk satu permintaan, supaya kolom kartu dan
     * aksi tidak menghitung pratinjau berulang.
     *
     * @var array<int, RingkasanDokumen>
     */
    private array $ringkasanDokumen = [];

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return static::penggunaAdalahGuruAktif() && $pengguna !== null && app(DokumenResmiService::class)->akunKepalaSekolah($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function getNavigationBadge(): ?string
    {
        $jumlah = app(DokumenResmiService::class)->jumlahMenunggu();

        return $jumlah > 0 ? (string) $jumlah : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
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
            ->query(fn (): Builder => app(DokumenResmiService::class)->queryUntukKepalaSekolah()->with('penyusun'))
            ->defaultSort('diajukan_pada')
            ->filters([
                SelectFilter::make('status')
                    ->label('Tampilkan')
                    ->options([
                        StatusDokumen::Menunggu->value => 'Menunggu persetujuan',
                        StatusDokumen::Disetujui->value => 'Disetujui (bisa dicabut)',
                    ])
                    ->default(StatusDokumen::Menunggu->value)
                    ->selectablePlaceholder(false),
            ], layout: FiltersLayout::AboveContent)
            ->columns([
                Stack::make([
                    TextColumn::make('jenis_label')
                        ->state(fn (DokumenResmi $record): string => app(DaftarJenisDokumen::class)->ambil($record->jenis)->label())
                        ->weight(FontWeight::Bold),
                    TextColumn::make('ringkasan')
                        ->state(fn (DokumenResmi $record): array => $this->barisRingkasan($record))
                        ->listWithLineBreaks()
                        ->wrap(),
                    TextColumn::make('keterangan_ajuan')
                        ->state(fn (DokumenResmi $record): string => 'Diajukan '.($record->diajukan_pada?->translatedFormat('j F Y, H.i') ?? '-').' oleh '.($record->penyusun->name ?? '-'))
                        ->color('gray'),
                ])->space(2),
            ])
            ->emptyStateHeading('Tidak ada dokumen')
            ->emptyStateDescription('Dokumen yang diajukan untuk disetujui muncul di sini.')
            ->recordActions([
                Action::make('lihatPdf')
                    ->label('Lihat PDF')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->button()
                    ->size(Size::Large)
                    ->url(fn (DokumenResmi $record): string => route('dokumen.pdf', $record))
                    ->openUrlInNewTab(),
                Action::make('setujui')
                    ->label('Setujui')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->button()
                    ->size(Size::Large)
                    ->visible(fn (DokumenResmi $record): bool => $record->status === StatusDokumen::Menunggu)
                    ->modalHeading('Setujui dokumen')
                    ->modalDescription('Dokumen akan ditandatangani atas nama Anda dan diberi QR verifikasi. Pastikan Anda sudah membuka PDF-nya.')
                    ->modalSubmitActionLabel('Setujui')
                    ->disabled(fn (DokumenResmi $record): bool => $this->ringkasan($record)->sidik === null)
                    ->tooltip(fn (DokumenResmi $record): ?string => $this->ringkasan($record)->galat)
                    ->schema(fn (): array => $this->skemaKonfirmasi())
                    ->action(function (DokumenResmi $record, array $data, Action $action): void {
                        $this->jalankan($action, 'Dokumen disetujui', function (User $pelaku) use ($record, $data): void {
                            $this->pastikanKataSandi($pelaku, $data);
                            app(DokumenResmiService::class)->setujui($pelaku, $record);
                        });
                    }),
                Action::make('tolak')
                    ->label('Tolak')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->button()
                    ->size(Size::Large)
                    ->visible(fn (DokumenResmi $record): bool => $record->status === StatusDokumen::Menunggu)
                    ->modalHeading('Tolak dokumen')
                    ->modalDescription('Dokumen yang ditolak bersifat akhir; penyusun membuat dokumen baru. Tuliskan catatannya untuk penyusun.')
                    ->modalSubmitActionLabel('Tolak')
                    ->schema([
                        Textarea::make('catatan')->label('Catatan penolakan')->rows(3)->required()->maxLength(2000),
                    ])
                    ->action(function (DokumenResmi $record, array $data, Action $action): void {
                        $this->jalankan($action, 'Dokumen ditolak', function (User $pelaku) use ($record, $data): void {
                            app(DokumenResmiService::class)->tolak($pelaku, $record, (string) ($data['catatan'] ?? ''));
                        });
                    }),
                Action::make('cabut')
                    ->label('Cabut')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->button()
                    ->size(Size::Large)
                    ->visible(fn (DokumenResmi $record): bool => $record->status === StatusDokumen::Disetujui)
                    ->modalHeading('Cabut dokumen')
                    ->modalDescription('Dokumen yang dicabut bersifat akhir dan halaman verifikasinya berubah menjadi Dicabut. Tuliskan alasannya.')
                    ->modalSubmitActionLabel('Cabut')
                    ->schema(fn (): array => [
                        Textarea::make('alasan')->label('Alasan pencabutan')->rows(3)->required()->maxLength(2000),
                        ...$this->skemaKonfirmasi(),
                    ])
                    ->action(function (DokumenResmi $record, array $data, Action $action): void {
                        $this->jalankan($action, 'Dokumen dicabut', function (User $pelaku) use ($record, $data): void {
                            $this->pastikanKataSandi($pelaku, $data);
                            app(DokumenResmiService::class)->cabut($pelaku, $record, (string) ($data['alasan'] ?? ''));
                        });
                    }),
            ]);
    }

    /**
     * Isian kata sandi, hanya bila konfirmasi 15 menit terakhir sudah habis.
     *
     * @return list<TextInput>
     */
    private function skemaKonfirmasi(): array
    {
        return [
            TextInput::make('kata_sandi')
                ->label('Kata sandi Anda')
                ->password()
                ->revealable()
                ->visible(fn (): bool => ! app(KonfirmasiKataSandi::class)->masihBerlaku()),
        ];
    }

    /**
     * Memeriksa kata sandi bila konfirmasi 15 menit sudah habis saat aksi
     * dikirim. Bila habis dan kolom sandi kosong (pertama kali maupun habis
     * sesudah dialog dibuka tanpa kolom sandi), satu pesan netral
     * (KonfirmasiKataSandi::PESAN_KOSONG) meminta kata sandi tanpa dihitung
     * percobaan gagal; kolom sandi tampil lagi di dialog.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function pastikanKataSandi(User $pelaku, array $data): void
    {
        $konfirmasi = app(KonfirmasiKataSandi::class);

        if ($konfirmasi->masihBerlaku()) {
            return;
        }

        $kataSandi = (string) ($data['kata_sandi'] ?? '');

        if ($kataSandi === '') {
            throw ValidationException::withMessages(['kata_sandi' => KonfirmasiKataSandi::PESAN_KOSONG]);
        }

        $konfirmasi->konfirmasi($pelaku, $kataSandi);
    }

    /**
     * Menjalankan aksi Service dan melaporkan hasilnya: galat pada kolom
     * formulir tampil di kolom itu, penolakan lain (hak, status, sidik
     * basi, alamat QR) menjadi notifikasi.
     *
     * @param  callable(User): void  $kerja
     */
    private function jalankan(Action $action, string $pesanBerhasil, callable $kerja): void
    {
        try {
            $kerja(self::pelaku());
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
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
     * Baris ringkasan sebuah kartu: "Label: nilai" dari kolom aman jenisnya
     * (tanpa baris jenis, yang sudah jadi judul kartu), atau alasan isinya
     * belum bisa disetujui.
     *
     * @return list<string>
     */
    private function barisRingkasan(DokumenResmi $dokumen): array
    {
        $ringkasan = $this->ringkasan($dokumen);
        $baris = [];

        foreach ($ringkasan->kolom as $label => $nilai) {
            if ($label !== 'Jenis dokumen' && $nilai !== '') {
                $baris[] = "{$label}: {$nilai}";
            }
        }

        if ($ringkasan->galat !== null) {
            $baris[] = $dokumen->status === StatusDokumen::Menunggu ? "Belum bisa disetujui: {$ringkasan->galat}" : $ringkasan->galat;
        }

        return $baris;
    }

    private function ringkasan(DokumenResmi $dokumen): RingkasanDokumen
    {
        return $this->ringkasanDokumen[(int) $dokumen->getKey()] ??= app(DokumenResmiService::class)->ringkasan($dokumen);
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
