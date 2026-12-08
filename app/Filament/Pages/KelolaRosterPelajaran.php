<?php

namespace App\Filament\Pages;

use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Foundation\Models\User;
use App\Filament\Support\AksiCetakRoster;
use App\Filament\Support\GalatValidasi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Roster pelajaran per semester (semester aktif atau sesudahnya, bawaan
 * semester aktif): setiap versi dengan keadaannya (Draf, Terjadwal, Berlaku,
 * Sudah lewat, menurut RosterService::statusVersi), tanggal mulai, jumlah
 * jam, dan asal salinannya. Buat draf (kosong atau salinan versi terbit
 * terakhir), Terbitkan (dengan pratinjau galat dan peringatan JP),
 * Batalkan versi terjadwal, Hapus draf, dan Lihat isi, semuanya lewat
 * RosterService. Isi draf diisi di halaman Susun Roster (tautan Susun
 * pada baris draf); di sini hanya dibaca. Cetak PDF setiap versi lewat
 * AksiCetakRoster (DokumenRoster dan PdfRoster). Akses mengikuti
 * VersiRosterPolicy; dikecualikan dari izin halaman Shield.
 */
class KelolaRosterPelajaran extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Jadwal';

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Roster Pelajaran';

    protected static ?string $title = 'Roster Pelajaran';

    protected static ?string $slug = 'roster-pelajaran';

    /**
     * Pilihan semester, dibaca sekali per permintaan.
     *
     * @var array<int, string>|null
     */
    private ?array $opsiSemester = null;

    /**
     * Semester pilihan per id, dibaca sekali per permintaan.
     *
     * @var array<int, Semester|null>
     */
    private array $semester = [];

    /**
     * Keadaan versi semester yang dipilih, dibaca sekali per permintaan dan
     * lagi sesudah perubahan.
     *
     * @var array<int, string>|null
     */
    private ?array $statusVersi = null;

    /**
     * Pratinjau terbit per "id versi|tanggal", supaya isian yang sama tidak
     * dihitung ulang dalam satu permintaan.
     *
     * @var array<string, array{galat: list<string>, peringatan: list<string>}>
     */
    private array $pratinjau = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', VersiRoster::class);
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
            Action::make('buatDraf')
                ->label('Buat draf')
                ->icon(Heroicon::OutlinedPlus)
                ->authorize(fn (): bool => $this->pelaku()->can('create', VersiRoster::class))
                ->visible(fn (): bool => ($semester = $this->semesterDipilih()) !== null && app(RosterService::class)->bisaBuatDraf($semester))
                ->modalHeading(fn (): string => 'Buat draf roster '.$this->labelSemester())
                ->fillForm(fn (): array => ['salin' => $this->bisaSalin()])
                ->schema([
                    Toggle::make('salin')
                        ->label('Salin isi roster terbit terakhir')
                        ->helperText('Matikan untuk memulai draf kosong.')
                        ->visible(fn (): bool => $this->bisaSalin()),
                ])
                ->action(function (array $data): void {
                    $semester = $this->semesterDipilih();

                    if ($semester === null) {
                        return;
                    }

                    try {
                        app(RosterService::class)->buatDraf($this->pelaku(), $semester, (bool) ($data['salin'] ?? false));
                    } catch (PelanggaranAturanAkademik $exception) {
                        Notification::make()->danger()->title($exception->getMessage())->send();

                        return;
                    }

                    $this->statusVersi = null;
                    Notification::make()->success()->title('Draf roster '.AktivitasAkademik::label($semester).' dibuat')->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->queryVersi())
            ->paginated(false)
            ->description(fn (): ?string => in_array(RosterService::STATUS_DRAF, $this->statusVersi(), true) ? 'Selesaikan atau hapus draf yang ada untuk membuat draf baru.' : null)
            ->emptyStateHeading('Roster masih kosong')
            ->emptyStateDescription('Belum ada roster untuk semester ini. Buat draf, lalu terbitkan.')
            ->columns([
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (VersiRoster $record): string => $this->statusVersi()[(int) $record->getKey()] ?? RosterService::STATUS_LEWAT)
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        RosterService::STATUS_BERLAKU => 'success',
                        RosterService::STATUS_TERJADWAL => 'info',
                        RosterService::STATUS_DRAF => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('berlaku_mulai')
                    ->label('Berlaku mulai')
                    ->formatStateUsing(fn (VersiRoster $record): string => (string) $record->berlaku_mulai?->translatedFormat('j M Y'))
                    ->placeholder('—'),
                TextColumn::make('jumlah_jam')
                    ->label('Jam per minggu')
                    ->state(fn (VersiRoster $record): string => (string) $record->getAttribute('entri_count')),
                TextColumn::make('disalin_dari')
                    ->label('Disalin dari')
                    ->state(fn (VersiRoster $record): ?string => $record->disalinDari?->berlaku_mulai === null ? null : 'Roster mulai '.$record->disalinDari->berlaku_mulai->translatedFormat('j M Y'))
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('semester_id')
                    ->label('Semester')
                    ->options(fn (): array => $this->opsiSemester())
                    ->default(fn (): ?int => array_key_first($this->opsiSemester()))
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query),
            ])
            ->recordActions([
                Action::make('lihatIsi')
                    ->label('Lihat isi')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->authorize('view')
                    ->modalHeading(fn (VersiRoster $record): string => AktivitasAkademik::label($record))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->schema(fn (VersiRoster $record): array => $this->isianIsi($record)),
                Action::make('susun')
                    ->label('Susun')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize('update')
                    ->visible(fn (VersiRoster $record): bool => $record->draf())
                    ->url(fn (VersiRoster $record): string => SusunRoster::getUrl(['semester' => $record->semester_id])),
                AksiCetakRoster::make(),
                Action::make('terbitkan')
                    ->label('Terbitkan')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->authorize('update')
                    ->visible(fn (VersiRoster $record): bool => $record->draf())
                    ->modalHeading('Terbitkan roster')
                    ->fillForm(fn (VersiRoster $record): array => ['berlaku_mulai' => app(RosterService::class)->tanggalTerbitTerawal($record->semester)])
                    ->schema(fn (VersiRoster $record): array => $this->isianTerbit($record))
                    ->action(function (VersiRoster $record, array $data, Action $action): void {
                        try {
                            $versi = app(RosterService::class)->terbitkan($this->pelaku(), $record, [
                                'berlaku_mulai' => $data['berlaku_mulai'] ?? null,
                                'konfirmasi' => (bool) ($data['konfirmasi'] ?? false),
                            ]);
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        }

                        $this->statusVersi = null;
                        Notification::make()->success()->title("Roster diterbitkan mulai {$versi->berlaku_mulai?->toDateString()}")->send();
                    }),
                Action::make('batalkan')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->authorize('update')
                    ->visible(fn (VersiRoster $record): bool => ($this->statusVersi()[(int) $record->getKey()] ?? null) === RosterService::STATUS_TERJADWAL)
                    ->requiresConfirmation()
                    ->modalDescription(fn (VersiRoster $record): string => 'Roster mulai '.$record->berlaku_mulai?->translatedFormat('j M Y').' dibatalkan; roster yang berlaku sekarang tetap dipakai.')
                    ->action(function (VersiRoster $record): void {
                        $tanggal = $record->berlaku_mulai?->toDateString();

                        try {
                            app(RosterService::class)->batalkan($this->pelaku(), $record);
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        $this->statusVersi = null;
                        Notification::make()->success()->title("Roster mulai {$tanggal} dibatalkan")->send();
                    }),
                Action::make('hapusDraf')
                    ->label('Hapus draf')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->authorize('delete')
                    ->visible(fn (VersiRoster $record): bool => $record->draf())
                    ->requiresConfirmation()
                    ->modalDescription(fn (VersiRoster $record): string => 'Draf dan '.(int) $record->getAttribute('entri_count').' jam isinya dihapus.')
                    ->action(function (VersiRoster $record): void {
                        try {
                            app(RosterService::class)->hapusDraf($this->pelaku(), $record);
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        $this->statusVersi = null;
                        Notification::make()->success()->title('Draf roster dihapus')->send();
                    }),
            ]);
    }

    /**
     * Isian Terbitkan: tanggal mulai, lalu pratinjau dari
     * RosterService::pratinjauTerbit untuk tanggal itu. Galat ditampilkan
     * sebagai daftar (terbitkan akan menolak); peringatan JP ditampilkan
     * dengan kotak konfirmasi yang wajib dicentang.
     *
     * @return list<DatePicker|Text|Checkbox>
     */
    private function isianTerbit(VersiRoster $draf): array
    {
        $pratinjau = fn (Get $get): array => $this->pratinjau($draf, $get('berlaku_mulai'));

        return [
            DatePicker::make('berlaku_mulai')
                ->label('Berlaku mulai')
                ->required()
                ->live()
                ->helperText('Roster ini berlaku mulai tanggal ini sampai roster berikutnya atau akhir semester. Hari ini hanya bisa dipilih kalau jam pelajaran pertama hari ini belum dimulai.'),
            Text::make(fn (Get $get): HtmlString => self::daftar('Belum bisa terbit:', $pratinjau($get)['galat']))
                ->color('danger')
                ->visible(fn (Get $get): bool => $pratinjau($get)['galat'] !== []),
            Text::make(fn (Get $get): HtmlString => self::daftar('Jumlah jam berbeda dari JP:', $pratinjau($get)['peringatan']))
                ->visible(fn (Get $get): bool => $pratinjau($get)['peringatan'] !== []),
            Checkbox::make('konfirmasi')
                ->label('Saya paham, terbitkan walaupun jumlah jamnya berbeda')
                ->accepted()
                ->visible(fn (Get $get): bool => $pratinjau($get)['peringatan'] !== []),
        ];
    }

    /**
     * Isi satu versi per hari (RosterService::isiPerHari), hanya baca.
     *
     * @return list<Section|Text>
     */
    private function isianIsi(VersiRoster $versi): array
    {
        $isi = app(RosterService::class)->isiPerHari($versi);

        if ($isi === []) {
            return [Text::make('Versi ini belum berisi jam pelajaran.')];
        }

        $bagian = [];

        foreach ($isi as $hari => $baris) {
            $bagian[] = Section::make($hari)->schema(array_map(fn (string $satu): Text => Text::make($satu), $baris));
        }

        return $bagian;
    }

    /**
     * @return array{galat: list<string>, peringatan: list<string>}
     */
    private function pratinjau(VersiRoster $draf, mixed $tanggal): array
    {
        $kunci = $draf->getKey().'|'.(is_string($tanggal) ? $tanggal : '');

        return $this->pratinjau[$kunci] ??= app(RosterService::class)->pratinjauTerbit($draf, $tanggal);
    }

    /**
     * @param  list<string>  $baris
     */
    private static function daftar(string $judul, array $baris): HtmlString
    {
        return new HtmlString(e($judul).'<br>'.implode('<br>', array_map(e(...), $baris)));
    }

    /**
     * @return Builder<VersiRoster>
     */
    private function queryVersi(): Builder
    {
        $semester = $this->semesterDipilih();

        if ($semester === null) {
            return VersiRoster::query()->whereRaw('1 = 0');
        }

        return app(RosterService::class)->daftarVersi($semester);
    }

    /**
     * Semester pilihan filter kalau termasuk pilihan yang sah, selain itu
     * semester aktif (pilihan pertama). Dibaca sekali per permintaan untuk
     * setiap pilihan, karena tabel, kolom, dan tombol menanyakannya
     * berkali-kali.
     */
    private function semesterDipilih(): ?Semester
    {
        $opsi = $this->opsiSemester();
        $pilihan = $this->tableFilters['semester_id']['value'] ?? null;
        $id = is_numeric($pilihan) && isset($opsi[(int) $pilihan]) ? (int) $pilihan : array_key_first($opsi);

        if ($id === null) {
            return null;
        }

        if (! array_key_exists($id, $this->semester)) {
            $this->semester[$id] = Semester::query()->with('tahunAjaran')->find($id);
        }

        return $this->semester[$id];
    }

    private function labelSemester(): string
    {
        $semester = $this->semesterDipilih();

        return $semester === null ? '' : AktivitasAkademik::label($semester);
    }

    private function bisaSalin(): bool
    {
        $semester = $this->semesterDipilih();

        return $semester !== null && app(RosterService::class)->bisaSalin($semester);
    }

    /**
     * @return array<int, string>
     */
    private function opsiSemester(): array
    {
        return $this->opsiSemester ??= app(RosterService::class)->opsiSemester();
    }

    /**
     * @return array<int, string>
     */
    private function statusVersi(): array
    {
        if ($this->statusVersi !== null) {
            return $this->statusVersi;
        }

        $semester = $this->semesterDipilih();

        return $this->statusVersi = $semester === null ? [] : app(RosterService::class)->statusVersi($semester);
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
