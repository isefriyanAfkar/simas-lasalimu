<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\People\Models\Siswa;
use App\Filament\Support\KhususGuru;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

/**
 * Profil Poin Siswa di panel guru (/guru/profil-poin-siswa), hanya
 * membaca, untuk guru BK, kepala sekolah, Pembina Kesiswaan, dan wali kelas
 * (PoinSiswa::bolehMembukaProfil). Semua data dibaca lewat PoinSiswa
 * (ringkasan, catatan, tindak lanjut, skorsing), yang menyaring baris rahasia
 * dan kolom teks bebas BK menurut penonton.
 *
 * Tanpa siswa terpilih halaman menampilkan daftar siswa tahun ajaran aktif
 * (PoinSiswa::queryDaftarSiswa, dibatasi menurut penonton: wali kelas hanya
 * siswa rombelnya), dengan total pelanggaran, total prestasi, dan tahap penuh
 * dari ringkasan. Klik baris membuka profil siswa itu (?siswa=id).
 *
 * Siswa terpilih dibaca dari properti siswaId (juga dari query string
 * ?siswa=). Properti itu bisa dimanipulasi, jadi setiap render menilai ulang
 * PoinSiswa::bolehMembukaProfilSiswa (cakupan hanya menurut peran kesiswaan;
 * peran super admin dan operator tidak menambah hak) dan menolak dengan
 * 403; id yang tidak ada juga 403.
 * Halaman guru tidak memakai izin Shield.
 */
class ProfilPoinSiswa extends Page implements HasTable
{
    use InteractsWithTable;
    use KhususGuru;

    protected string $view = 'filament.guru.pages.profil-poin-siswa';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserCircle;

    protected static ?int $navigationSort = 70;

    protected static ?string $navigationLabel = 'Profil Poin Siswa';

    protected static ?string $title = 'Profil Poin Siswa';

    protected static ?string $slug = 'profil-poin-siswa';

    #[Url(as: 'siswa')]
    public int|string|null $siswaId = null;

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return static::penggunaAdalahGuruAktif() && $pengguna !== null && app(PoinSiswa::class)->bolehMembukaProfil($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->siswaTerpilih();
    }

    public function updatedSiswaId(): void
    {
        $this->siswaTerpilih();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(RombelSiswa::class)->denganRombelTahunAjaranAktif(
                app(PoinSiswa::class)->queryDaftarSiswa(self::pelaku())->with('user'),
            ))
            ->defaultSort(fn (Builder $query): Builder => app(PoinSiswa::class)->urutkanDaftarSiswa($query))
            ->defaultPaginationPageOption(25)
            ->recordUrl(fn (Siswa $record): string => self::getUrl(['siswa' => $record->getKey()]))
            ->filters([
                SelectFilter::make('rombel')
                    ->label('Rombel')
                    ->options(fn (): array => app(RombelSiswa::class)->opsiRombelTahunAjaranAktif())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? app(RombelSiswa::class)->diRombel($query, (int) $data['value'])
                        : $query),
                SelectFilter::make('tahap')
                    ->label('Tahap')
                    ->options(self::opsiTahap())
                    ->query(fn (Builder $query, array $data): Builder => app(PoinSiswa::class)->saringTahapDaftarSiswa($query, $data['value'] ?? null)),
            ])
            ->columns([
                TextColumn::make('nis')
                    ->label('NIS')
                    ->searchable()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => self::urutanNis($query, $direction)),
                TextColumn::make('user.name')
                    ->label('Nama')
                    ->searchable(),
                TextColumn::make('rombel')
                    ->label('Rombel')
                    ->state(fn (Siswa $record): string => app(RombelSiswa::class)->rombelTermuat($record)->nama ?? 'Tanpa rombel'),
                TextColumn::make('total_pelanggaran')
                    ->label('Total pelanggaran')
                    ->state(fn (Siswa $record): int => (int) $record->getAttribute('total_pelanggaran'))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('total_pelanggaran', $direction)),
                TextColumn::make('total_prestasi')
                    ->label('Total prestasi')
                    ->state(fn (Siswa $record): int => (int) $record->getAttribute('total_prestasi'))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('total_prestasi', $direction)),
                TextColumn::make('tahap')
                    ->label('Tahap')
                    ->state(fn (Siswa $record): string => self::labelTahap($record->getAttribute('tahap_poin'))),
            ])
            ->emptyStateHeading('Belum ada siswa')
            ->emptyStateDescription('Tidak ada siswa yang bisa Anda lihat di tahun ajaran aktif.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $siswa = $this->siswaTerpilih();
        $pembaca = app(PoinSiswa::class);
        $pengguna = self::pelaku();
        $umum = [
            'tampilkanKeteranganRahasia' => ! $pembaca->bolehMelihatRahasia($pengguna),
            'hanyaWaliKelas' => $pembaca->adalahHanyaWaliKelas($pengguna),
        ];

        if ($siswa === null) {
            return ['siswa' => null, ...$umum];
        }

        return [
            'siswa' => $siswa,
            'rombel' => app(RombelSiswa::class)->rombelTahunAjaranAktif($siswa),
            'ringkasan' => $pembaca->ringkasan($pengguna, $siswa),
            'catatan' => $pembaca->catatan($pengguna, $siswa),
            'tindakLanjut' => $pembaca->tindakLanjut($pengguna, $siswa),
            'skorsing' => $pembaca->skorsing($siswa, $pengguna),
            'bolehRahasia' => $pembaca->bolehMelihatRahasia($pengguna),
            'urlDaftar' => self::getUrl(),
            ...$umum,
        ];
    }

    /**
     * Siswa yang dipilih, atau null kalau belum ada. Id yang tidak ada dan
     * siswa yang tidak boleh dilihat penonton sama-sama dijawab 403.
     */
    private function siswaTerpilih(): ?Siswa
    {
        if ($this->siswaId === null || $this->siswaId === '') {
            return null;
        }

        $siswa = is_numeric($this->siswaId) ? Siswa::query()->with('user')->find((int) $this->siswaId) : null;

        abort_unless($siswa !== null && app(PoinSiswa::class)->bolehMembukaProfilSiswa(self::pelaku(), $siswa), 403);

        return $siswa;
    }

    /**
     * NIS sebagai angka (urutan yang sama dengan daftar siswa lain).
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    private static function urutanNis(Builder $query, string $direction): Builder
    {
        return $query->urutanNis($direction);
    }

    /**
     * @return array<int|string, string>
     */
    private static function opsiTahap(): array
    {
        $opsi = [];

        foreach (TahapPoin::cases() as $tahap) {
            $opsi[(string) $tahap->value] = $tahap->label();
        }

        return $opsi + ['belum' => 'Belum ada tahap'];
    }

    private static function labelTahap(mixed $nilai): string
    {
        return $nilai === null ? 'Belum ada tahap' : (TahapPoin::tryFrom((int) $nilai)?->label() ?? 'Belum ada tahap');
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
