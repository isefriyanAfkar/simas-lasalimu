<?php

namespace App\Filament\Guru\Pages\Persuratan;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Enums\SifatSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\KodeSuratService;
use App\Domains\Persuratan\Services\PetugasPersuratan;
use App\Domains\Persuratan\Services\RegisterSuratKeluar;
use App\Domains\Persuratan\Services\SuratKeluarService;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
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

/**
 * Surat Keluar di panel guru (/guru/surat-keluar), hanya untuk Petugas
 * Persuratan, guru maupun tendik (PetugasPersuratan::akunAdalahPetugas; bukan
 * izin Shield). Halaman ini bertanda TerbukaBagiPetugasPersuratan karena
 * menjaga aksesnya sendiri. Daftar kerja dibaca lewat
 * RegisterSuratKeluar::queryKerja, bawaannya menampilkan draf.
 *
 * Aksi (hanya memanggil SuratKeluarService; layar tidak memanggil
 * DokumenResmiService untuk surat keluar):
 * - Susun surat (header) dan Ubah (draf): formulir kode surat (hanya yang
 *   aktif), hal, alamat penerima, isi, lampiran, dan sifat. Galat isian
 *   tampil di kolomnya.
 * - Ajukan (draf): nomor surat diberikan saat diajukan dan ditampilkan di
 *   notifikasi; penolakan (kode sudah nonaktif, tempat tanda tangan belum
 *   diatur, dan sebagainya) tampil sebagai notifikasi.
 * - Lihat PDF: pratinjau atau cetak lewat rute dokumen.pdf di tab baru.
 * - Salin ke draf baru: hanya untuk surat Ditolak atau Dicabut; nomor lama
 *   tetap di barisnya sebagai "tidak terpakai" dan salinan belum bernomor.
 * Surat yang sudah Disetujui terkunci; koreksinya lewat pencabutan oleh
 * kepala sekolah lalu salin.
 */
class SusunSuratKeluar extends Page implements HasTable, TerbukaBagiPetugasPersuratan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?int $navigationSort = 81;

    protected static ?string $navigationLabel = 'Surat Keluar';

    protected static ?string $title = 'Surat Keluar';

    protected static ?string $slug = 'surat-keluar';

    /**
     * Kolom formulir isian; galat Service pada kolom ini tampil di kolom.
     *
     * @var list<string>
     */
    private const array KOLOM_FORM = ['kode_surat_id', 'hal', 'alamat_penerima', 'isi', 'lampiran', 'sifat'];

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return $pengguna !== null && app(PetugasPersuratan::class)->akunAdalahPetugas($pengguna);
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
            Action::make('susun')
                ->label('Susun surat')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Susun surat keluar')
                ->modalDescription('Surat disimpan sebagai draf. Nomor surat baru diberikan saat surat diajukan.')
                ->modalSubmitActionLabel('Simpan draf')
                ->fillForm(['sifat' => SifatSurat::Biasa->value])
                ->schema(self::skemaIsian())
                ->action(function (array $data, Action $action): void {
                    $this->simpan($action, 'Draf surat disimpan', fn (User $pelaku) => app(SuratKeluarService::class)->susun($pelaku, $data));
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
        $register = app(RegisterSuratKeluar::class);

        return $table
            ->query(fn (): Builder => $register->queryKerja(self::pelaku()))
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label('Tampilkan')
                    ->options(fn (): array => $register->pilihanStatus())
                    ->default('draf')
                    ->placeholder('Semua status')
                    ->query(fn (Builder $query, array $data): Builder => $register->saringStatus($query, $data['value'] ?? null)),
            ])
            ->columns([
                TextColumn::make('nomor')
                    ->label('Nomor surat')
                    ->placeholder('Belum bernomor')
                    ->searchable(),
                TextColumn::make('hal')
                    ->label('Hal')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('alamat_penerima')
                    ->label('Penerima')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('sifat')
                    ->label('Sifat')
                    ->formatStateUsing(fn (SifatSurat $state): string => $state->label()),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->state(fn (SuratKeluar $record): string => $register->statusLabel($record))
                    ->color(fn (SuratKeluar $record): string => $register->warnaStatus($record)),
                TextColumn::make('keterangan')
                    ->label('Keterangan')
                    ->state(fn (SuratKeluar $record): ?string => $register->keterangan($record))
                    ->placeholder('—')
                    ->wrap(),
            ])
            ->emptyStateHeading('Tidak ada surat')
            ->emptyStateDescription('Surat yang Anda susun muncul di sini. Pakai tombol Susun surat untuk membuat draf baru.')
            ->recordActions([
                Action::make('ubah')
                    ->label('Ubah')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->color('gray')
                    ->visible(fn (SuratKeluar $record): bool => $register->bolehDiubah($record))
                    ->modalHeading('Ubah draf surat')
                    ->modalSubmitActionLabel('Simpan')
                    ->fillForm(fn (SuratKeluar $record): array => $register->isianForm($record))
                    ->schema(self::skemaIsian())
                    ->action(function (SuratKeluar $record, array $data, Action $action): void {
                        $this->simpan($action, 'Draf surat diperbarui', fn (User $pelaku) => app(SuratKeluarService::class)->ubahIsian($pelaku, $record, $data));
                    }),
                Action::make('ajukan')
                    ->label('Ajukan')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->visible(fn (SuratKeluar $record): bool => $register->bolehDiajukan($record))
                    ->requiresConfirmation()
                    ->modalHeading('Ajukan surat ke kepala sekolah')
                    ->modalDescription('Surat diberi nomor saat diajukan dan tidak bisa diubah lagi. Kalau ditolak atau dicabut, nomornya tidak dipakai ulang dan surat disalin ke draf baru.')
                    ->modalSubmitActionLabel('Ajukan')
                    ->action(function (SuratKeluar $record): void {
                        $hasil = $this->jalankan(fn (User $pelaku): SuratKeluar => app(SuratKeluarService::class)->ajukan($pelaku, $record));

                        if ($hasil !== null) {
                            Notification::make()->success()->title("Surat diajukan ke kepala sekolah. Nomor surat: {$hasil->nomor}")->send();
                        }
                    }),
                Action::make('lihatPdf')
                    ->label('Lihat PDF')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->visible(fn (SuratKeluar $record): bool => $record->dokumen_resmi_id !== null)
                    ->url(fn (SuratKeluar $record): string => route('dokumen.pdf', $record->dokumen_resmi_id))
                    ->openUrlInNewTab(),
                Action::make('salin')
                    ->label('Salin ke draf baru')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->color('gray')
                    ->visible(fn (SuratKeluar $record): bool => $register->bolehDisalin($record))
                    ->requiresConfirmation()
                    ->modalHeading('Salin ke draf baru')
                    ->modalDescription('Isi surat disalin ke draf baru tanpa nomor. Nomor surat lama tetap tercatat sebagai tidak terpakai.')
                    ->modalSubmitActionLabel('Salin')
                    ->action(function (SuratKeluar $record): void {
                        $hasil = $this->jalankan(fn (User $pelaku): SuratKeluar => app(SuratKeluarService::class)->salinKeDraf($pelaku, $record));

                        if ($hasil !== null) {
                            Notification::make()->success()->title('Surat disalin ke draf baru. Nomor diberikan saat diajukan.')->send();
                        }
                    }),
            ]);
    }

    /**
     * @return list<Select|TextInput|Textarea>
     */
    private static function skemaIsian(): array
    {
        return [
            Select::make('kode_surat_id')
                ->label('Kode surat')
                ->options(fn (): array => app(KodeSuratService::class)->pilihanAktif())
                ->searchable()
                ->required(),
            TextInput::make('hal')
                ->label('Hal')
                ->required()
                ->maxLength(255),
            Textarea::make('alamat_penerima')
                ->label('Kepada Yth.')
                ->helperText('Satu baris per baris alamat.')
                ->rows(3)
                ->required()
                ->maxLength(500),
            Textarea::make('isi')
                ->label('Isi surat')
                ->helperText('Teks biasa. Pisahkan paragraf dengan satu baris kosong.')
                ->rows(10)
                ->required()
                ->maxLength(10000),
            TextInput::make('lampiran')
                ->label('Lampiran')
                ->maxLength(255),
            Select::make('sifat')
                ->label('Sifat')
                ->options(SifatSurat::pilihanSuratKeluar())
                ->required()
                ->selectablePlaceholder(false),
        ];
    }

    /**
     * Menyimpan isian lewat Service: galat pada kolom formulir tampil di
     * kolom itu, penolakan lain (hak) sebagai notifikasi.
     *
     * @param  callable(User): mixed  $kerja
     */
    private function simpan(Action $action, string $pesanBerhasil, callable $kerja): void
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
     * Menjalankan aksi Service tanpa formulir; penolakan tampil sebagai
     * notifikasi dan hasilnya null.
     *
     * @param  callable(User): SuratKeluar  $kerja
     */
    private function jalankan(callable $kerja): ?SuratKeluar
    {
        try {
            return $kerja(self::pelaku());
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();
        }

        return null;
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
