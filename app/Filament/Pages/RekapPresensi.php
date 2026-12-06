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
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Totals over a range of dates (this month by default; quick choices for
 * the active semester and school year): per rombel, and per person of a
 * group, optionally for one rombel. Read through PresensiGerbang. Open to
 * whoever may see the daily records (operator, Petugas Presensi);
 * excluded from Shield's page permissions.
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
     * bulan: this month; semester and tahun_ajaran: the active ones (left
     * unchanged when there is none).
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
            [$this->dari, $this->sampai] = [$hariIni->startOfMonth()->toDateString(), $hariIni->endOfMonth()->toDateString()];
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

        return [
            'opsiRombel' => app(RombelSiswa::class)->opsiRombelTahunAjaranAktif(),
            'perRombel' => $laporan->rekapPerRombel($dari, $sampai),
            'perOrang' => $laporan->rekapPerOrang($kelompok, $dari, $sampai, $kelompok === KelompokPresensi::Siswa && is_numeric($this->rombelId) ? (int) $this->rombelId : null),
        ];
    }
}
