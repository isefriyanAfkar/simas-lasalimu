<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Services\PilihanSiswaPoin;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\People\Models\Siswa;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;

/**
 * Profil Poin Siswa di panel guru (/guru/profil-poin-siswa), hanya
 * membaca, untuk guru BK, kepala sekolah, Pembina Kesiswaan, dan wali kelas
 * (PoinSiswa::bolehMembukaProfil). Semua data dibaca lewat PoinSiswa
 * (ringkasan, catatan, tindak lanjut, skorsing), yang menyaring baris rahasia
 * dan kolom teks bebas BK menurut penonton. Pilihan siswa dari
 * PilihanSiswaPoin dengan batas penonton (wali kelas hanya siswa
 * rombelnya).
 *
 * Siswa terpilih dibaca dari properti siswaId (juga dari query string
 * ?siswa=). Properti itu bisa dimanipulasi, jadi setiap render menilai ulang
 * PoinSiswa::bolehMelihat dan menolak dengan 403; id yang tidak ada juga 403.
 * Halaman guru tidak memakai izin Shield.
 */
class ProfilPoinSiswa extends Page
{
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

        return $pengguna !== null && app(PoinSiswa::class)->bolehMembukaProfil($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->siswaTerpilih();
        $this->getSchema('form')?->fill(['siswaId' => $this->siswaId]);
    }

    public function updatedSiswaId(): void
    {
        $this->siswaTerpilih();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('siswaId')
                ->label('Siswa')
                ->placeholder('Ketik nama atau NIS')
                ->searchable()
                ->live()
                ->getSearchResultsUsing(fn (string $search): array => app(PilihanSiswaPoin::class)->cari($search, self::pelaku()))
                ->getOptionLabelUsing(fn (mixed $value): ?string => is_numeric($value) ? app(PilihanSiswaPoin::class)->label((int) $value, self::pelaku()) : null)
                ->helperText('Wali kelas hanya melihat siswa rombelnya.'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $siswa = $this->siswaTerpilih();

        if ($siswa === null) {
            return ['siswa' => null];
        }

        $pembaca = app(PoinSiswa::class);
        $pengguna = self::pelaku();

        return [
            'siswa' => $siswa,
            'rombel' => app(RombelSiswa::class)->rombelTahunAjaranAktif($siswa),
            'ringkasan' => $pembaca->ringkasan($pengguna, $siswa),
            'catatan' => $pembaca->catatan($pengguna, $siswa),
            'tindakLanjut' => $pembaca->tindakLanjut($pengguna, $siswa),
            'skorsing' => $pembaca->skorsing($siswa, $pengguna),
            'bolehRahasia' => $pembaca->bolehMelihatRahasia($pengguna),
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

        abort_unless($siswa !== null && app(PoinSiswa::class)->bolehMelihat(self::pelaku(), $siswa), 403);

        return $siswa;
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
