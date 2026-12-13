<?php

namespace App\Filament\Pages;

use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\JadwalPresensi;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PengaturanPresensiService;
use App\Domains\Attendance\Services\WaktuPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KecocokanHariSekolah;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Filament\Support\GalatValidasi;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Waktu presensi mingguan kedua kelompok: setiap versi tiap kelompok dan
 * hari, bertanda Berlaku (berlaku hari ini), Terjadwal (mulai tanggal
 * berikutnya), atau Sudah lewat (sudah digantikan). Ubah pada versi yang
 * berlaku atau terjadwal menjadwalkan waktu baru mulai tanggal pilihan lewat
 * WaktuPresensiService; versi yang sudah digantikan tetap seperti semula.
 * Juga pengaturan presensi (tanggal mulai presensi dan jurnal) lewat
 * PengaturanPresensiService. Terbuka bagi yang boleh melihat waktu presensi
 * (operator, super_admin); dikecualikan dari izin halaman Shield.
 */
class KelolaPengaturanPresensi extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 90;

    protected static ?string $navigationLabel = 'Pengaturan Presensi';

    protected static ?string $title = 'Pengaturan Presensi';

    protected static ?string $slug = 'pengaturan-presensi';

    /**
     * Id versi mingguan yang berlaku hari ini, dibaca sekali per request
     * untuk JadwalPresensi::statusVersi.
     *
     * @var list<int>|null
     */
    private ?array $idVersiBerlaku = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', WaktuPresensi::class);
    }

    public function getSubheading(): string
    {
        $pengaturan = app(PengaturanPresensi::class);
        $mulai = $pengaturan->mulai_berlaku === null
            ? 'belum ditetapkan (penutupan hari belum berjalan)'
            : CarbonImmutable::parse($pengaturan->mulai_berlaku)->translatedFormat('j F Y');

        $jurnal = $pengaturan->jurnal_mulai_berlaku === null
            ? 'belum ditetapkan (penutupan jurnal belum berjalan)'
            : CarbonImmutable::parse($pengaturan->jurnal_mulai_berlaku)->translatedFormat('j F Y');

        $poin = $pengaturan->poin_mulai_berlaku === null
            ? 'belum ditetapkan (poin otomatis belum berlaku)'
            : CarbonImmutable::parse($pengaturan->poin_mulai_berlaku)->translatedFormat('j F Y');

        return "Presensi berlaku mulai: {$mulai}. Jurnal mengajar berlaku mulai: {$jurnal}. Poin otomatis berlaku mulai: {$poin}.";
    }

    public function content(Schema $schema): Schema
    {
        $tidakCocok = app(KecocokanHariSekolah::class)->ketidakcocokan();

        return $schema->components([
            Callout::make('Hari pelajaran dan hari gerbang siswa tidak cocok')
                ->warning()
                ->description(new HtmlString(implode('<br>', array_map(e(...), [
                    ...$tidakCocok,
                    'Samakan waktu presensi siswa di bawah dengan jadwal jam pelajaran mingguan, supaya Isi jurnal dan penutupan memakai hari yang sama.',
                ]))))
                ->visible($tidakCocok !== []),
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('ubahPengaturan')
                ->label('Ubah pengaturan')
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->authorize(fn (): bool => $this->pelaku()->can('Update:WaktuPresensi'))
                ->fillForm(fn (): array => [
                    'mulai_berlaku' => app(PengaturanPresensi::class)->mulai_berlaku,
                    'jurnal_mulai_berlaku' => app(PengaturanPresensi::class)->jurnal_mulai_berlaku,
                    'poin_mulai_berlaku' => app(PengaturanPresensi::class)->poin_mulai_berlaku,
                ])
                ->schema([
                    DatePicker::make('mulai_berlaku')
                        ->label('Presensi berlaku mulai')
                        ->helperText('Hari sebelum tanggal ini tidak pernah ditutup dan tidak menghasilkan alpa. Isi sebelum hari pertama: hari ini hanya bisa dipilih sebelum jam Mulai masuk hari ini, sesudahnya paling cepat besok. Tidak bisa dimundurkan setelah ada hari yang ditutup. Selama kosong, kios menolak semua scan.'),
                    DatePicker::make('jurnal_mulai_berlaku')
                        ->label('Jurnal mengajar berlaku mulai')
                        ->helperText('Mulai tanggal ini, setiap tanggal yang sudah lewat ditutup: jam mengajar tanpa jurnal menjadi tidak terisi, dan siswa "tidak hadir" menjadi alpa atau bolos. Tidak bisa sebelum hari ini, dan tidak bisa dimundurkan setelah ada tanggal yang ditutup. Selama kosong, jurnal tidak pernah ditutup.'),
                    DatePicker::make('poin_mulai_berlaku')
                        ->label('Poin otomatis berlaku mulai')
                        ->helperText('Mulai tanggal ini, alpa, terlambat, dan bolos siswa menghasilkan poin pelanggaran otomatis (E-POIN). Hari sebelum tanggal ini tidak pernah menghasilkan poin otomatis. Tidak bisa sebelum hari ini: masa sebelum titik nol sudah diwakili saldo awal dari aplikasi lama, dan hitung mundur berisiko menghitung alpa dua kali. Selama kosong, poin otomatis belum berlaku sama sekali, jadi pemasangan tidak menghasilkan poin mendadak. Memajukan tanggal ditolak selama masih ada catatan poin otomatis aktif sebelum tanggal baru; pesan galat memuat perintah untuk membatalkannya lebih dulu. Mengosongkan tanggal membatalkan catatan otomatis di hari yang kini di luar masa berlaku pada hitung ulang berikutnya.'),
                ])
                ->action(function (array $data, Action $action): void {
                    try {
                        app(PengaturanPresensiService::class)->simpan($this->pelaku(), $data);
                    } catch (ValidationException $exception) {
                        throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                    }

                    app()->forgetInstance(PengaturanPresensi::class);
                    Notification::make()->success()->title('Pengaturan presensi disimpan')->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => WaktuPresensi::query()->orderByRaw("kelompok = 'ptk'")->orderBy('hari')->orderBy('berlaku_kunci'))
            ->paginated(false)
            ->defaultGroup(Group::make('kelompok')
                ->label('Kelompok')
                ->titlePrefixedWithLabel(false)
                ->orderQueryUsing(fn (Builder $query): Builder => $query)
                ->getTitleFromRecordUsing(fn (WaktuPresensi $record): string => $record->kelompok->label()))
            ->groupingSettingsHidden()
            ->columns([
                TextColumn::make('hari')
                    ->label('Hari')
                    ->formatStateUsing(fn (WaktuPresensi $record): string => $record->hari->label()),
                TextColumn::make('berlaku_mulai')
                    ->label('Berlaku mulai')
                    ->formatStateUsing(fn (WaktuPresensi $record): string => $record->berlaku_mulai?->translatedFormat('j M Y') ?? 'Sejak awal')
                    ->default('Sejak awal'),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (WaktuPresensi $record): string => $this->status($record))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        JadwalPresensi::VERSI_BERLAKU => 'success',
                        JadwalPresensi::VERSI_TERJADWAL => 'info',
                        default => 'gray',
                    }),
                IconColumn::make('hari_sekolah')
                    ->label('Hari sekolah')
                    ->boolean(),
                TextColumn::make('mulai_masuk')->label('Mulai masuk')->formatStateUsing(self::jam(...))->placeholder('—'),
                TextColumn::make('batas_masuk')->label('Batas masuk')->formatStateUsing(self::jam(...))->placeholder('—'),
                TextColumn::make('mulai_pulang')->label('Mulai pulang')->formatStateUsing(self::jam(...))->placeholder('—'),
                TextColumn::make('batas_pulang')->label('Batas pulang')->formatStateUsing(self::jam(...))->placeholder('—'),
            ])
            ->recordActions([
                Action::make('ubah')
                    ->label('Ubah')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize('update')
                    ->visible(fn (WaktuPresensi $record): bool => $this->status($record) !== JadwalPresensi::VERSI_SUDAH_LEWAT)
                    ->modalHeading(fn (WaktuPresensi $record): string => "Waktu presensi {$record->kelompok->label()}, {$record->hari->label()}")
                    ->fillForm(fn (WaktuPresensi $record): array => [
                        'berlaku_mulai' => app(JadwalPresensi::class)->tanggalBawaanUbah($record),
                        'hari_sekolah' => $record->hari_sekolah,
                        'mulai_masuk' => $record->mulai_masuk,
                        'batas_masuk' => $record->batas_masuk,
                        'mulai_pulang' => $record->mulai_pulang,
                        'batas_pulang' => $record->batas_pulang,
                    ])
                    ->schema([
                        DatePicker::make('berlaku_mulai')
                            ->label('Berlaku mulai')
                            ->required()
                            ->helperText('Waktu baru berlaku mulai tanggal ini; hari-hari sebelumnya tetap memakai waktu lama. Paling cepat hari ini selama presensi kelompok ini hari ini belum dibuka, atau besok. Mengisi tanggal versi terjadwal mengubah versi itu; tanggal lain membuat versi baru, dan versi terjadwal yang lama tetap ada sampai dibatalkan.'),
                        Toggle::make('hari_sekolah')
                            ->label('Hari sekolah')
                            ->live(),
                        TimePicker::make('mulai_masuk')->label('Mulai masuk')->seconds(false)->helperText('Scan sebelum jam ini ditolak.')->visible(fn (Get $get): bool => (bool) $get('hari_sekolah'))->required(),
                        TimePicker::make('batas_masuk')->label('Batas masuk')->seconds(false)->helperText('Scan sesudah jam ini dicatat terlambat.')->visible(fn (Get $get): bool => (bool) $get('hari_sekolah'))->required(),
                        TimePicker::make('mulai_pulang')->label('Mulai pulang')->seconds(false)->helperText('Mulai jam ini scan dicatat sebagai pulang. Sebelumnya scan dicatat sebagai masuk, dan scan ulang hanya menampilkan sudah tercatat.')->visible(fn (Get $get): bool => (bool) $get('hari_sekolah'))->required(),
                        TimePicker::make('batas_pulang')->label('Batas pulang')->seconds(false)->helperText('Sesudah jam ini hari ditutup: yang tidak datang dicatat alpa.')->visible(fn (Get $get): bool => (bool) $get('hari_sekolah'))->required(),
                    ])
                    ->action(function (WaktuPresensi $record, array $data, Action $action): void {
                        try {
                            app(WaktuPresensiService::class)->ubah($record, $data);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        }

                        $this->idVersiBerlaku = null;
                        Notification::make()->success()->title("Waktu presensi {$record->kelompok->label()}, {$record->hari->label()} dijadwalkan mulai {$data['berlaku_mulai']}")->send();
                    }),
                Action::make('batalkan')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(fn (WaktuPresensi $record): string => $record->berlaku_mulai?->toDateString() === app(WaktuSekolah::class)->hariIni()
                        ? 'Versi ini berlaku mulai hari ini. Kalau dibatalkan, hari ini kembali memakai waktu sebelumnya.'
                        : 'Versi terjadwal ini dihapus; waktu yang berlaku sekarang tetap dipakai.')
                    ->authorize('update')
                    ->visible(fn (WaktuPresensi $record): bool => app(JadwalPresensi::class)->bolehDibatalkan($record))
                    ->action(function (WaktuPresensi $record): void {
                        try {
                            app(WaktuPresensiService::class)->batalkan($record);
                        } catch (PelanggaranAturanPresensi $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        $this->idVersiBerlaku = null;
                        Notification::make()->success()->title("Jadwal waktu presensi {$record->kelompok->label()}, {$record->hari->label()} dibatalkan")->send();
                    }),
            ]);
    }

    /**
     * Status versi menurut JadwalPresensi::statusVersi. Versi yang berlaku
     * hari ini dibaca sekali per request, dan dibaca lagi sesudah Ubah atau
     * Batalkan mengubahnya.
     */
    private function status(WaktuPresensi $record): string
    {
        $this->idVersiBerlaku ??= app(JadwalPresensi::class)->idVersiBerlaku(app(WaktuSekolah::class)->hariIni());

        return app(JadwalPresensi::class)->statusVersi($record, $this->idVersiBerlaku);
    }

    /**
     * "07:15:00" → "07:15".
     */
    private static function jam(?string $state): ?string
    {
        return $state === null ? null : substr($state, 0, 5);
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
