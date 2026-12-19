<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Attendance\Policies\RekapPresensiKelasPolicy;
use App\Domains\Attendance\Services\RekapPresensiKelas;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Filament\Support\KhususGuru;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

/**
 * Rekap kehadiran kelas di panel guru (/guru/rekap), hanya membaca. Siapa
 * melihat apa diputuskan RekapPresensiKelasPolicy (lewat gate), datanya
 * dibaca lewat RekapPresensiKelas; halaman ini tidak menghitung apa pun
 * sendiri. Galat rentang dari Service ditampilkan sebagai pesan di
 * bagiannya, sehingga ringkasan satu semester tetap tampil walaupun daftar
 * rinci dibatasi 62 hari.
 *
 * Bagian yang tampil:
 * - Per siswa dan Pertemuan: rombel terpilih, hanya untuk yang boleh
 *   melihatnya lengkap (wali kelas rombel itu, kepala sekolah);
 * - Alpa dan bolos: rombel terpilih, untuk semua yang boleh melihat rombel;
 * - Semua rombel: kepala sekolah (semua status) dan guru BK (hanya alpa dan
 *   bolos);
 * - Jam tidak terisi per guru: kepala sekolah;
 * - Kehadiran harian (gerbang) semester ini: wali kelas rombel itu.
 */
class RekapKelas extends Page
{
    use KhususGuru;

    /**
     * Kolom jumlah kehadiran: semua status untuk yang melihat lengkap, alpa
     * dan bolos saja untuk guru BK.
     */
    private const array KOLOM_LENGKAP = ['hadir' => 'Hadir', 'sakit' => 'Sakit', 'izin' => 'Izin', 'dispensasi' => 'Dispensasi', 'tidak_hadir' => 'Tidak hadir', 'alpa' => 'Alpa', 'bolos' => 'Bolos', 'skorsing' => 'Skorsing'];

    private const array KOLOM_ALPA_BOLOS = ['alpa' => 'Alpa', 'bolos' => 'Bolos'];

    protected string $view = 'filament.guru.pages.rekap-kelas';

    protected static ?string $title = 'Rekap kehadiran kelas';

    protected static ?string $navigationLabel = 'Rekap';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 20;

    #[Url]
    public int|string $rombel = '';

    #[Url]
    public string $dari = '';

    #[Url]
    public string $sampai = '';

    /**
     * Isian tanggal di layar. Rentang $dari dan $sampai (yang dibaca rekap)
     * baru berubah saat tombol Terapkan ditekan, supaya memilih tanggal
     * tidak menghitung ulang rekap di setiap ketukan.
     */
    public string $isianDari = '';

    public string $isianSampai = '';

    public static function getRoutePath(Panel $panel): string
    {
        return '/rekap';
    }

    public static function canAccess(): bool
    {
        $pengguna = Filament::auth()->user();

        return static::penggunaAdalahGuruAktif() && $pengguna instanceof User && Gate::forUser($pengguna)->allows('lihatRekapPresensiKelas');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $hariIni = app(WaktuSekolah::class)->hariIni();

        if ($this->dari === '') {
            $this->dari = CarbonImmutable::parse($hariIni)->startOfMonth()->toDateString();
        }

        if ($this->sampai === '') {
            $this->sampai = $hariIni;
        }

        if ($this->rombel === '') {
            $this->rombel = array_key_first($this->pilihanRombel()) ?? '';
        }

        $this->isianDari = $this->dari;
        $this->isianSampai = $this->sampai;
    }

    /**
     * Memakai isian tanggal sebagai rentang rekap.
     */
    public function terapkan(): void
    {
        $this->dari = $this->isianDari;
        $this->sampai = $this->isianSampai;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $pilihanRombel = $this->pilihanRombel();
        $rombel = $this->rombel === '' ? null : Rombel::query()->find((int) $this->rombel);

        if ($rombel !== null) {
            abort_unless(Gate::allows('lihatRekapRombel', [$rombel]), 403);
        }

        $rekap = app(RekapPresensiKelas::class);
        $lengkap = $rombel !== null && Gate::allows('lihatRekapLengkap', [$rombel]);
        $kepalaSekolah = Gate::allows('lihatJamTidakTerisiPerGuru');
        $galat = [];
        $baca = function (string $bagian, Closure $ambil) use (&$galat): ?array {
            try {
                return $ambil();
            } catch (ValidationException $exception) {
                $galat[$bagian] = (string) collect($exception->errors())->flatten()->first();

                return null;
            }
        };

        return [
            'pilihanRombel' => $pilihanRombel,
            'namaRombel' => $rombel?->nama,
            'kolom' => $lengkap ? self::KOLOM_LENGKAP : self::KOLOM_ALPA_BOLOS,
            'kolomSemua' => $kepalaSekolah ? self::KOLOM_LENGKAP : self::KOLOM_ALPA_BOLOS,
            'perSiswa' => $lengkap ? $baca('perSiswa', fn (): array => $rekap->perSiswa($rombel, $this->dari, $this->sampai)) : null,
            'pertemuan' => $lengkap ? $baca('rinci', fn (): array => $rekap->pertemuanRombel($rombel, $this->dari, $this->sampai)) : null,
            'alpaBolos' => $rombel !== null ? $baca('rinci', fn (): array => $rekap->alpaBolos($this->dari, $this->sampai, $rombel)) : null,
            'semuaRombel' => Gate::allows('lihatRekapSemuaRombel') ? $baca('semuaRombel', fn (): array => $rekap->perRombel($this->dari, $this->sampai)) : null,
            'jamTidakTerisi' => $kepalaSekolah ? $baca('jamTidakTerisi', fn (): array => $rekap->jamTidakTerisiPerGuru($this->dari, $this->sampai)) : null,
            'gerbang' => $rombel !== null && Gate::allows('lihatGerbangSemester', [$rombel]) ? $rekap->gerbangSemester($rombel) : null,
            'tampilSemuaRombel' => Gate::allows('lihatRekapSemuaRombel'),
            'tampilJamTidakTerisi' => $kepalaSekolah,
            'galat' => $galat,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function pilihanRombel(): array
    {
        /** @var User $pengguna */
        $pengguna = Filament::auth()->user();

        return app(RekapPresensiKelasPolicy::class)->pilihanRombel($pengguna);
    }
}
