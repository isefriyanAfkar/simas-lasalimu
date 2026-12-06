<?php

namespace App\Filament\Pages;

use App\Domains\Academic\Enums\SumberJamPelajaran;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Services\HariPelajaran;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PolaJamMingguanService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\SlotJamPelajaran;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Filament\Support\GalatValidasi;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The weekly lesson schedule: every version of each day of the week, with
 * its lesson time pattern (or no lessons), marked Berlaku (in force today),
 * Terjadwal (from a later date) or Sudah lewat (replaced). Atur jadwal
 * starts on the first day without any version; Atur jadwal and Ubah
 * schedule a pattern for a day from a chosen date, Batalkan removes a
 * scheduled version, all through PolaJamMingguanService. Lihat tanggal
 * shows what JamPelajaran::untuk reads for one date. Access follows
 * PolaJamMingguanPolicy (the PolaJam permissions); excluded from Shield's
 * page permissions.
 */
class KelolaJadwalJamPelajaran extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Jadwal';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Jadwal Jam Pelajaran';

    protected static ?string $title = 'Jadwal Jam Pelajaran';

    protected static ?string $slug = 'jadwal-jam-pelajaran';

    /**
     * The status of a version that has been replaced.
     */
    private const string SUDAH_LEWAT = 'Sudah lewat';

    /**
     * The date shown by Lihat tanggal (Y-m-d), or null.
     */
    public ?string $tanggalDilihat = null;

    /**
     * Ids of the weekly versions in force today, read once per request.
     *
     * @var list<int>|null
     */
    private ?array $idVersiBerlaku = null;

    /**
     * The earliest date a change may take effect, read once per request.
     */
    private ?string $terawal = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', PolaJamMingguan::class);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(fn (): string => $this->judulDilihat())
                ->visible(fn (): bool => $this->tanggalDilihat !== null)
                ->schema(fn (): array => array_map(
                    fn (string $baris): Text => Text::make($baris),
                    $this->barisDilihat(),
                )),
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('lihatTanggal')
                ->label('Lihat tanggal')
                ->icon(Heroicon::OutlinedEye)
                ->color('gray')
                ->fillForm(fn (): array => ['tanggal' => $this->tanggalDilihat ?? app(WaktuSekolah::class)->hariIni()])
                ->schema([
                    DatePicker::make('tanggal')
                        ->label('Tanggal')
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $this->tanggalDilihat = CarbonImmutable::parse((string) $data['tanggal'])->toDateString();
                }),
            Action::make('aturJadwal')
                ->label('Atur jadwal')
                ->icon(Heroicon::OutlinedPlus)
                ->authorize(fn (): bool => $this->pelaku()->can('create', PolaJamMingguan::class))
                ->fillForm(fn (): array => [
                    'hari' => app(PolaJamMingguanService::class)->hariTanpaJadwal()?->value,
                    'berlaku_mulai' => app(JamPelajaran::class)->tanggalBerlakuTerawal(),
                    'ada_pelajaran' => true,
                ])
                ->schema([
                    Select::make('hari')
                        ->label('Hari')
                        ->options(self::opsiHari())
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set) => self::majukanTanggal($get, $set, self::hariDari($get))),
                    ...self::isianVersi(fn (Get $get): ?Hari => self::hariDari($get)),
                ])
                ->action(fn (array $data, Action $action) => $this->simpan($data, $action)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => PolaJamMingguan::query()->with('polaJam')->orderBy('hari')->orderBy('berlaku_mulai'))
            ->paginated(false)
            ->emptyStateHeading('Belum ada jadwal')
            ->emptyStateDescription('Hari tanpa jadwal tidak punya jam pelajaran. Buat pola jam dulu, lalu pakai Atur jadwal.')
            ->columns([
                TextColumn::make('hari')
                    ->label('Hari')
                    ->formatStateUsing(fn (PolaJamMingguan $record): string => $record->hari->label()),
                TextColumn::make('berlaku_mulai')
                    ->label('Berlaku mulai')
                    ->formatStateUsing(fn (PolaJamMingguan $record): string => $record->berlaku_mulai->translatedFormat('j M Y')),
                TextColumn::make('pola')
                    ->label('Pola jam')
                    ->state(fn (PolaJamMingguan $record): string => $record->polaJam->nama ?? 'Tidak ada pelajaran'),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (PolaJamMingguan $record): string => $this->status($record))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Berlaku' => 'success',
                        'Terjadwal' => 'info',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                Action::make('ubah')
                    ->label('Ubah')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize('update')
                    ->visible(fn (PolaJamMingguan $record): bool => $this->status($record) !== self::SUDAH_LEWAT)
                    ->modalHeading(fn (PolaJamMingguan $record): string => "Jam pelajaran {$record->hari->label()}")
                    ->fillForm(fn (PolaJamMingguan $record): array => [
                        'berlaku_mulai' => $this->status($record) === 'Terjadwal'
                            ? $record->berlaku_mulai->toDateString()
                            : app(PolaJamMingguanService::class)->tanggalBerlakuTerawal($record->hari, $record->polaJam),
                        'ada_pelajaran' => $record->pola_jam_id !== null,
                        'pola_jam_id' => $record->pola_jam_id,
                    ])
                    ->schema(fn (PolaJamMingguan $record): array => self::isianVersi(fn (): Hari => $record->hari))
                    ->action(fn (PolaJamMingguan $record, array $data, Action $action) => $this->simpan(['hari' => $record->hari->value, ...$data], $action)),
                Action::make('batalkan')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Versi terjadwal ini dihapus; jadwal yang berlaku sekarang tetap dipakai.')
                    ->authorize('update')
                    ->visible(fn (PolaJamMingguan $record): bool => $this->status($record) === 'Terjadwal')
                    ->schema(fn (PolaJamMingguan $record): array => self::isianBatal(app(PolaJamMingguanService::class)->peringatanBatal($record)))
                    ->action(function (PolaJamMingguan $record, array $data, Action $action): void {
                        try {
                            app(PolaJamMingguanService::class)->batalkan($this->pelaku(), $record, (bool) ($data['konfirmasi'] ?? false));
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        }

                        $this->idVersiBerlaku = null;
                        $this->terawal = null;
                        Notification::make()->success()->title("Jadwal jam pelajaran {$record->hari->label()} mulai {$record->berlaku_mulai->toDateString()} dibatalkan")->send();
                    }),
            ]);
    }

    /**
     * Jam roster yang hilang kalau versi dibatalkan
     * (PolaJamMingguanService::peringatanBatal), dengan kotak konfirmasi.
     * Kosong kalau tidak ada yang hilang.
     *
     * @param  list<string>  $peringatan
     * @return list<Text|Checkbox>
     */
    private static function isianBatal(array $peringatan): array
    {
        if ($peringatan === []) {
            return [];
        }

        return [
            Text::make(new HtmlString(implode('<br>', array_map(e(...), $peringatan)))),
            Checkbox::make('konfirmasi')
                ->label('Saya paham, batalkan walaupun jam roster itu hilang')
                ->accepted(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  hari, berlaku_mulai, ada_pelajaran, pola_jam_id, konfirmasi
     */
    private function simpan(array $data, Action $action): void
    {
        $adaPelajaran = (bool) ($data['ada_pelajaran'] ?? false);

        try {
            $versi = app(PolaJamMingguanService::class)->ubah($this->pelaku(), [
                'hari' => $data['hari'] ?? null,
                'berlaku_mulai' => $data['berlaku_mulai'] ?? null,
                'pola_jam_id' => $adaPelajaran ? ($data['pola_jam_id'] ?? null) : null,
                'konfirmasi' => (bool) ($data['konfirmasi'] ?? false),
            ]);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
        }

        $this->idVersiBerlaku = null;
        $this->terawal = null;
        Notification::make()->success()->title("Jam pelajaran {$versi->hari->label()} dijadwalkan mulai {$versi->berlaku_mulai->toDateString()}")->send();
    }

    /**
     * Isian tanggal dan pola sebuah versi. Memilih pola (atau tanpa
     * pelajaran) memajukan tanggal ke tanggal paling awal yang boleh untuk
     * hari dan pola itu (PolaJamMingguanService::tanggalBerlakuTerawal);
     * tanggal lebih akhir yang dipilih sendiri dipertahankan. Jam roster
     * yang hilang dengan isian ini tampil langsung, dengan kotak konfirmasi;
     * peringatan itu disimpan per isian selama satu permintaan, karena isi,
     * visible, dan kotak centang menanyakannya berkali-kali dalam satu render.
     *
     * @param  Closure(Get): ?Hari  $hari
     * @return list<DatePicker|Toggle|Select|Text|Checkbox>
     */
    private static function isianVersi(Closure $hari): array
    {
        $simpanan = [];
        $peringatan = function (Get $get) use ($hari, &$simpanan): array {
            $data = self::dataPeringatan($get, $hari($get));

            return $simpanan[serialize($data)] ??= app(PolaJamMingguanService::class)->peringatan($data);
        };

        return [
            DatePicker::make('berlaku_mulai')
                ->label('Berlaku mulai')
                ->required()
                ->live()
                ->helperText('Jadwal baru berlaku mulai tanggal ini; hari-hari sebelumnya tetap memakai jadwal lama. Hari ini hanya bisa dipilih kalau jam pelajaran hari ini, menurut jadwal lama maupun baru, belum dimulai; selain itu paling cepat besok. Mengisi tanggal jadwal yang sudah dijadwalkan mengubah jadwal itu.'),
            Toggle::make('ada_pelajaran')
                ->label('Ada pelajaran')
                ->live()
                ->afterStateUpdated(fn (Get $get, Set $set) => self::majukanTanggal($get, $set, $hari($get))),
            Select::make('pola_jam_id')
                ->label('Pola jam')
                ->options(fn (): array => app(PolaJamService::class)->pilihan())
                ->visible(fn (Get $get): bool => (bool) $get('ada_pelajaran'))
                ->required()
                ->live()
                ->afterStateUpdated(fn (Get $get, Set $set) => self::majukanTanggal($get, $set, $hari($get))),
            Text::make(fn (Get $get): HtmlString => new HtmlString(implode('<br>', array_map(e(...), $peringatan($get)))))
                ->visible(fn (Get $get): bool => $peringatan($get) !== []),
            Checkbox::make('konfirmasi')
                ->label('Saya paham, simpan walaupun jam roster itu hilang')
                ->accepted()
                ->visible(fn (Get $get): bool => $peringatan($get) !== []),
        ];
    }

    /**
     * Isian yang dikirim ke PolaJamMingguanService::peringatan (jam roster
     * yang hilang dengan isian ini).
     *
     * @return array{hari: int|null, berlaku_mulai: mixed, pola_jam_id: mixed}
     */
    private static function dataPeringatan(Get $get, ?Hari $hari): array
    {
        $adaPelajaran = (bool) $get('ada_pelajaran');

        return [
            'hari' => $hari?->value,
            'berlaku_mulai' => $get('berlaku_mulai'),
            'pola_jam_id' => $adaPelajaran ? $get('pola_jam_id') : null,
        ];
    }

    /**
     * Move the date forward to the earliest one for the chosen day and
     * pattern; nothing while either is not chosen yet.
     */
    private static function majukanTanggal(Get $get, Set $set, ?Hari $hari): void
    {
        $adaPelajaran = (bool) $get('ada_pelajaran');
        $polaJamId = $get('pola_jam_id');

        if ($hari === null || ($adaPelajaran && ! is_numeric($polaJamId))) {
            return;
        }

        $terawal = app(PolaJamMingguanService::class)->tanggalBerlakuTerawalUntukId($hari, $adaPelajaran ? (int) $polaJamId : null);
        $tanggal = $get('berlaku_mulai');

        if ($terawal !== null && (! is_string($tanggal) || $tanggal === '' || $tanggal < $terawal)) {
            $set('berlaku_mulai', $terawal);
        }
    }

    private static function hariDari(Get $get): ?Hari
    {
        $nilai = $get('hari');

        return is_numeric($nilai) ? Hari::tryFrom((int) $nilai) : null;
    }

    /**
     * @return array<int, string>
     */
    private static function opsiHari(): array
    {
        $opsi = [];

        foreach (Hari::cases() as $hari) {
            $opsi[$hari->value] = $hari->label();
        }

        return $opsi;
    }

    /**
     * "Jumat, 11 Desember 2026: pola Jumat, 6 jam pelajaran", or the reason
     * there are no lessons.
     */
    private function judulDilihat(): string
    {
        $hari = $this->hariDilihat();

        if ($hari === null) {
            return '';
        }

        $tanggal = CarbonImmutable::parse($hari->tanggal)->locale('id')->translatedFormat('l, j F Y');

        return $tanggal.': '.match ($hari->sumber) {
            SumberJamPelajaran::Libur => "libur ({$hari->nama}), tidak ada pelajaran",
            SumberJamPelajaran::TanpaPola => 'tidak ada pelajaran',
            SumberJamPelajaran::PeriodeKhusus => "periode {$hari->nama}, {$hari->jumlahJamPelajaran()} jam pelajaran",
            SumberJamPelajaran::Mingguan => "pola {$hari->nama}, {$hari->jumlahJamPelajaran()} jam pelajaran",
        };
    }

    /**
     * "Apel 06.45–07.00", "Jam ke-1 07.00–07.45", one per slot.
     *
     * @return list<string>
     */
    private function barisDilihat(): array
    {
        return array_map(function (SlotJamPelajaran $slot): string {
            $rentang = str_replace(':', '.', $slot->mulai).'–'.str_replace(':', '.', $slot->selesai);

            return ($slot->jamKe === null ? $slot->jenis->label() : "Jam ke-{$slot->jamKe}").' '.$rentang;
        }, $this->hariDilihat()->slot ?? []);
    }

    private function hariDilihat(): ?HariPelajaran
    {
        return $this->tanggalDilihat === null ? null : app(JamPelajaran::class)->untuk($this->tanggalDilihat);
    }

    /**
     * Terjadwal when the version has not started (dated on or after the
     * earliest date a change may take effect, as PolaJamMingguanService
     * decides: a version dated today stays Terjadwal until today's first
     * slot), Berlaku when it is the version in force on the last day that
     * can no longer change, else Sudah lewat. Read once per request, and again
     * after a change.
     */
    private function status(PolaJamMingguan $record): string
    {
        $this->terawal ??= app(JamPelajaran::class)->tanggalBerlakuTerawal();

        if ($record->berlaku_mulai->toDateString() >= $this->terawal) {
            return 'Terjadwal';
        }

        $this->idVersiBerlaku ??= app(JamPelajaran::class)->idVersiBerlaku(CarbonImmutable::parse($this->terawal)->subDay()->toDateString());

        return in_array((int) $record->getKey(), $this->idVersiBerlaku, true) ? 'Berlaku' : self::SUDAH_LEWAT;
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
