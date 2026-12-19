<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\TindakLanjutService;
use App\Filament\Support\AksiSuratTindakLanjut;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\KhususGuru;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Tindak Lanjut di panel guru (/guru/tindak-lanjut), hanya untuk guru BK
 * (PetugasKesiswaan::akunAdalahBk). Daftar tindak lanjut tahap tahun ajaran
 * aktif dibaca lewat PoinSiswa::queryTindakLanjut, disaring menurut status
 * (bawaan: menunggu). Aksi Selesaikan pada baris yang menunggu memanggil
 * TindakLanjutService::selesaikan; penolakan Service tampil di field form
 * aksi. Surat tindak lanjut adalah dokumen resmi yang harus disetujui
 * kepala sekolah: kolom Surat menampilkan status dokumennya, dan aksi
 * Susun surat, Pratinjau, Ubah isian, dan Cetak surat pada baris
 * mengikuti status itu (AksiSuratTindakLanjut). Nomor surat adalah isian
 * dokumen (bawaannya diambil dari nomor_surat baris), bukan perubahan atas
 * kolom itu. Halaman guru tidak memakai izin Shield.
 */
class TindakLanjut extends Page implements HasTable
{
    use InteractsWithTable;
    use KhususGuru;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 60;

    protected static ?string $navigationLabel = 'Tindak Lanjut';

    protected static ?string $title = 'Tindak Lanjut';

    protected static ?string $slug = 'tindak-lanjut';

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return static::penggunaAdalahGuruAktif() && $pengguna !== null && app(PetugasKesiswaan::class)->akunAdalahBk($pengguna);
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
                TextColumn::make('status_surat')
                    ->label('Surat')
                    ->state(fn (TindakLanjutPoin $record): string => AksiSuratTindakLanjut::statusSurat($record))
                    ->description(fn (TindakLanjutPoin $record): ?string => AksiSuratTindakLanjut::keteranganStatus($record)),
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
                ...AksiSuratTindakLanjut::aksi(),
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
