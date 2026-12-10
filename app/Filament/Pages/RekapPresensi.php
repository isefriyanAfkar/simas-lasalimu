<?php

namespace App\Filament\Pages;

use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Rekap rentang tanggal (bawaannya awal bulan ini sampai hari ini; pilihan
 * cepat semester dan tahun ajaran aktif): per rombel, dan per orang sebuah
 * kelompok, boleh untuk satu rombel. Rentang dipotong sampai hari terakhir
 * yang sudah ditutup (PresensiGerbang::rentangDitutup), dengan keterangan
 * di layar; kehadiran hari ini dilihat di Laporan Harian. Dibaca lewat
 * PresensiGerbang. Terbuka bagi yang boleh melihat catatan harian
 * (operator, Petugas Presensi); dikecualikan dari izin halaman Shield.
 */
class RekapPresensi extends Page
{
    protected string $view = 'filament.pages.rekap-presensi';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Rekap Presensi';

    protected static ?string $title = 'Rekap Presensi';

    protected static ?string $slug = 'rekap-presensi';

    public string $dari = '';

    public string $sampai = '';

    public string $kelompok = 'siswa';

    public ?string $rombelId = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', PresensiHarian::class);
    }

    public function mount(): void
    {
        $this->pilihRentang('bulan');
    }

    /**
     * bulan: awal bulan ini sampai hari ini; semester dan tahun_ajaran:
     * yang aktif (tidak berubah kalau tidak ada).
     */
    public function pilihRentang(string $rentang): void
    {
        $hariIni = app(WaktuSekolah::class)->sekarang();
        $periode = app(PeriodeAkademik::class);
        $pilihan = match ($rentang) {
            'semester' => $periode->semesterAktif(),
            'tahun_ajaran' => $periode->tahunAjaranAktif(),
            default => null,
        };

        if ($rentang === 'bulan') {
            [$this->dari, $this->sampai] = [$hariIni->startOfMonth()->toDateString(), $hariIni->toDateString()];
        } elseif ($pilihan !== null) {
            [$this->dari, $this->sampai] = [$pilihan->tanggal_mulai->toDateString(), $pilihan->tanggal_selesai->toDateString()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tanggalSah = fn (string $tanggal): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) === 1;
        $dari = $tanggalSah($this->dari) ? $this->dari : app(WaktuSekolah::class)->hariIni();
        $sampai = $tanggalSah($this->sampai) ? $this->sampai : $dari;
        $kelompok = KelompokPresensi::tryFrom($this->kelompok) ?? KelompokPresensi::Siswa;
        $laporan = app(PresensiGerbang::class);
        $rentangSiswa = $laporan->rentangDitutup(KelompokPresensi::Siswa, $dari, $sampai);
        $rentangOrang = $laporan->rentangDitutup($kelompok, $dari, $sampai);

        return [
            'opsiRombel' => app(RombelSiswa::class)->opsiRombelTahunAjaranAktif(),
            'perRombel' => $laporan->rekapPerRombel($rentangSiswa['dari'], $rentangSiswa['sampai']),
            'perOrang' => $laporan->rekapPerOrang($kelompok, $rentangOrang['dari'], $rentangOrang['sampai'], $kelompok === KelompokPresensi::Siswa && is_numeric($this->rombelId) ? (int) $this->rombelId : null),
            'keteranganPerRombel' => self::keteranganRentang($rentangSiswa),
            'keteranganPerOrang' => self::keteranganRentang($rentangOrang),
        ];
    }

    /**
     * Keterangan di bawah judul tabel kalau rentangnya dipotong sampai hari
     * terakhir yang sudah ditutup (PresensiGerbang::rentangDitutup), atau
     * null.
     *
     * @param  array{dari: string, sampai: string, dipotong: bool}  $rentang
     */
    private static function keteranganRentang(array $rentang): ?string
    {
        if (! $rentang['dipotong']) {
            return null;
        }

        $awal = $rentang['sampai'] < $rentang['dari']
            ? 'Belum ada hari yang sudah ditutup pada rentang ini.'
            : 'Dihitung sampai '.CarbonImmutable::parse($rentang['sampai'])->translatedFormat('j F Y').', hari terakhir yang sudah ditutup.';

        return $awal.' Kehadiran hari ini dilihat di halaman Laporan Harian.';
    }
}
