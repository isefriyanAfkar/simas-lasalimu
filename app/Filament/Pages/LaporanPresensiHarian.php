<?php

namespace App\Filament\Pages;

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
 * One date (today by default): per rombel of the active school year, the
 * students per status and those not recorded yet; and every active staff
 * member with their record. Read through PresensiGerbang. Open to whoever
 * may see the daily records (operator, Petugas Presensi); excluded from
 * Shield's page permissions.
 */
class LaporanPresensiHarian extends Page
{
    protected string $view = 'filament.pages.laporan-presensi-harian';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Laporan Harian';

    protected static ?string $title = 'Laporan Presensi Harian';

    protected static ?string $slug = 'laporan-presensi-harian';

    public string $tanggal = '';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', PresensiHarian::class);
    }

    public function mount(): void
    {
        $this->tanggal = app(WaktuSekolah::class)->hariIni();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tanggal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->tanggal) === 1 ? $this->tanggal : app(WaktuSekolah::class)->hariIni();
        $laporan = app(PresensiGerbang::class);

        return [
            'perRombel' => $laporan->harianPerRombel($tanggal),
            'ptk' => $laporan->harianPtk($tanggal),
        ];
    }
}
