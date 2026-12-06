<?php

namespace App\Filament\Resources\KelompokMapelPilihans\RelationManagers;

use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Siswa;
use App\Filament\Support\GalatValidasi;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Anggota satu kelompok: ditambah satu per satu atau beberapa sekaligus
 * (dari daftar siswa yang masih boleh masuk, disaring per rombel), dengan
 * laporan per siswa, lewat KelompokMapelPilihanService. Siswa yang bentrok
 * dengan kelompok di roster langsung diperingatkan dengan kotak konfirmasi.
 * Siswa yang sudah keluar tetap tercantum dengan statusnya (riwayat).
 * Setiap baris menunjukkan berapa kelompok mapel pilihan yang diikuti siswa
 * itu di semester ini; tidak ada batasnya.
 */
class AnggotaKelompokRelationManager extends RelationManager
{
    protected static string $relationship = 'anggota';

    protected static ?string $title = 'Anggota';

    protected static ?string $modelLabel = 'anggota';

    private ?bool $bolehUbah = null;

    private ?int $tahunAjaranId = null;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('view', $ownerRecord) && $user->can('viewAny', Siswa::class);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn (): string => $this->judul())
            ->query(fn (): Builder => app(KelompokMapelPilihanService::class)->denganJumlahPilihan(
                app(RombelSiswa::class)->denganRombelDi($this->kelompok()->anggota()->getQuery()->with('siswa.user'), $this->tahunAjaranId(), 'siswa'),
            ))
            ->paginated(false)
            ->columns([
                TextColumn::make('siswa.nis')
                    ->label('NIS'),
                TextColumn::make('siswa.user.name')
                    ->label('Nama'),
                TextColumn::make('rombel')
                    ->label('Rombel')
                    ->state(fn (AnggotaKelompokMapelPilihan $record): ?string => app(RombelSiswa::class)->rombelTermuatDi($record->siswa, $this->tahunAjaranId())?->nama)
                    ->placeholder('—'),
                TextColumn::make('jumlah_pilihan')
                    ->label('Mapel pilihan diambil')
                    ->state(fn (AnggotaKelompokMapelPilihan $record): int => (int) $record->getAttribute('jumlah_pilihan')),
                TextColumn::make('siswa.status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (StatusSiswa $state): string => $state->label())
                    ->color(fn (StatusSiswa $state): string => $state === StatusSiswa::Aktif ? 'success' : 'gray'),
            ])
            ->headerActions([
                Action::make('tambah')
                    ->label('Tambah anggota')
                    ->icon(Heroicon::OutlinedUserPlus)
                    ->authorize(fn (): bool => $this->bolehUbah())
                    ->visible(fn (): bool => $this->bolehUbah())
                    ->schema([
                        Select::make('siswa_id')
                            ->label('Siswa')
                            ->options(fn (): array => app(KelompokMapelPilihanService::class)->opsiSiswa($this->kelompok()))
                            ->validationMessages(['in' => 'Siswa ini baru saja dinonaktifkan atau sudah masuk kelompok lain untuk mapel ini. Pilih siswa lain.'])
                            ->searchable()
                            ->live()
                            ->required(),
                        ...$this->isianBentrok(fn (Get $get): array => is_numeric($get('siswa_id')) ? [(int) $get('siswa_id')] : [], 'Saya paham, tetap tambahkan siswa ini'),
                    ])
                    ->action(function (array $data, Action $action): void {
                        try {
                            app(KelompokMapelPilihanService::class)->tambahAnggota($this->pelaku(), $this->kelompok(), Siswa::query()->findOrFail($data['siswa_id']), (bool) ($data['konfirmasi'] ?? false));
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        }

                        Notification::make()->success()->title('Anggota ditambahkan')->send();
                    }),
                Action::make('tambahSekaligus')
                    ->label('Tambah sekaligus')
                    ->icon(Heroicon::OutlinedUserGroup)
                    ->authorize(fn (): bool => $this->bolehUbah())
                    ->visible(fn (): bool => $this->bolehUbah())
                    ->schema([
                        Select::make('rombel_id')
                            ->label('Rombel')
                            ->options(fn (): array => $this->opsiRombel())
                            ->placeholder('Semua rombel tingkat ini')
                            ->live(),
                        CheckboxList::make('siswa_id')
                            ->label('Siswa')
                            ->options(fn (Get $get): array => app(KelompokMapelPilihanService::class)->opsiSiswa($this->kelompok(), is_numeric($get('rombel_id')) ? (int) $get('rombel_id') : null))
                            ->bulkToggleable()
                            ->live()
                            ->required(),
                        ...$this->isianBentrok(fn (Get $get): array => array_values(array_map('intval', (array) $get('siswa_id'))), 'Tambahkan juga siswa yang bentrok', wajib: false),
                    ])
                    ->action(function (array $data): void {
                        $dipilih = array_values(array_map('intval', (array) ($data['siswa_id'] ?? [])));
                        $siswa = Siswa::query()->with('user')->whereKey($dipilih)->get()
                            ->sortBy(fn (Siswa $satu): int|false => array_search((int) $satu->getKey(), $dipilih, true))
                            ->values();
                        $hasil = app(KelompokMapelPilihanService::class)->tambahAnggotaBanyak($this->pelaku(), $this->kelompok(), $siswa, (bool) ($data['konfirmasi'] ?? false));
                        $berhasil = count($hasil['berhasil']);
                        $gagal = count($hasil['gagal']);
                        $rincian = $siswa->filter(fn (Siswa $satu): bool => isset($hasil['gagal'][$satu->getKey()]))
                            ->map(fn (Siswa $satu): string => $hasil['gagal'][$satu->getKey()])
                            ->implode("\n");

                        Notification::make()
                            ->title("{$berhasil} siswa ditambahkan, {$gagal} gagal")
                            ->body($rincian === '' ? null : $rincian)
                            ->{$gagal === 0 ? 'success' : 'warning'}()
                            ->send();
                    }),
            ])
            ->recordActions([
                Action::make('keluarkan')
                    ->label('Keluarkan')
                    ->icon(Heroicon::OutlinedUserMinus)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => $this->bolehUbah())
                    ->visible(fn (AnggotaKelompokMapelPilihan $record): bool => $this->bolehUbah() && $record->siswa->status === StatusSiswa::Aktif)
                    ->action(function (AnggotaKelompokMapelPilihan $record): void {
                        try {
                            app(KelompokMapelPilihanService::class)->keluarkanAnggota($this->pelaku(), $record);
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title("{$record->siswa->user->name} dikeluarkan dari kelompok")->send();
                    }),
            ])
            ->toolbarActions([]);
    }

    /**
     * Peringatan bentrok roster untuk siswa yang dipilih
     * (KelompokMapelPilihanService::peringatanAnggota), satu baris per siswa,
     * dengan kotak konfirmasi. Kalau $wajib, kotak itu harus dicentang untuk
     * menyimpan; kalau tidak (tambah sekaligus), siswa yang bentrok tanpa
     * centang dilaporkan gagal per baris. Hasilnya disimpan per pilihan
     * siswa selama satu permintaan, karena isi, visible, dan kotak centang
     * menanyakannya berkali-kali dalam satu render.
     *
     * @param  Closure(Get): list<int>  $siswaId
     * @return list<Text|Checkbox>
     */
    private function isianBentrok(Closure $siswaId, string $labelKonfirmasi, bool $wajib = true): array
    {
        $simpanan = [];
        $peringatan = function (Get $get) use ($siswaId, &$simpanan): array {
            $dipilih = $siswaId($get);

            return $simpanan[implode(',', $dipilih)] ??= app(KelompokMapelPilihanService::class)->peringatanAnggota($this->kelompok(), $dipilih);
        };

        return [
            Text::make(fn (Get $get): HtmlString => new HtmlString('Bentrok dengan roster yang berlaku atau terjadwal:<br>'.implode('<br>', array_map(e(...), $peringatan($get)))))
                ->visible(fn (Get $get): bool => $peringatan($get) !== []),
            Checkbox::make('konfirmasi')
                ->label($labelKonfirmasi)
                ->accepted($wajib)
                ->visible(fn (Get $get): bool => $peringatan($get) !== []),
        ];
    }

    /**
     * "Anggota (24 dari 25)", or "Anggota (24, tanpa batas)"; only active
     * students are counted.
     */
    private function judul(): string
    {
        $kelompok = $this->kelompok();
        $jumlah = app(KelompokMapelPilihanService::class)->jumlahAnggotaAktif($kelompok);

        return $kelompok->kapasitas === null ? "Anggota ({$jumlah}, tanpa batas)" : "Anggota ({$jumlah} dari {$kelompok->kapasitas})";
    }

    /**
     * The rombel of the group's tingkat in its semester's school year.
     *
     * @return array<int, string>
     */
    private function opsiRombel(): array
    {
        $kelompok = $this->kelompok();

        return Rombel::query()
            ->where('tahun_ajaran_id', $kelompok->semester->tahun_ajaran_id)
            ->where('tingkat', $kelompok->tingkat->value)
            ->urutanTampilan()
            ->get()
            ->mapWithKeys(fn (Rombel $rombel): array => [(int) $rombel->getKey() => $rombel->nama])
            ->all();
    }

    /**
     * Worked out once per request: every row asks it.
     */
    private function bolehUbah(): bool
    {
        if ($this->bolehUbah !== null) {
            return $this->bolehUbah;
        }

        $kelompok = $this->kelompok();
        $user = Filament::auth()->user();

        return $this->bolehUbah = $user instanceof User && $user->can('update', $kelompok) && app(KelompokMapelPilihanService::class)->terbuka($kelompok);
    }

    private function tahunAjaranId(): int
    {
        return $this->tahunAjaranId ??= (int) $this->kelompok()->semester->tahun_ajaran_id;
    }

    private function kelompok(): KelompokMapelPilihan
    {
        /** @var KelompokMapelPilihan $kelompok */
        $kelompok = $this->getOwnerRecord();

        return $kelompok;
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
