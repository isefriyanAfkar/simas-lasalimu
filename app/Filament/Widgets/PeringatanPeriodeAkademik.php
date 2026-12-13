<?php

namespace App\Filament\Widgets;

use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Attendance\Services\JadwalPresensi;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Peringatan di dasbor admin supaya presensi gerbang tidak berhenti tanpa
 * disadari: (1) semester aktif berakhir dalam 14 hari atau kurang dan belum
 * ada semester sesudahnya, atau (2) hari ini hari kerja tetapi tidak masuk
 * semester mana pun, sehingga presensi gerbang ditolak. Tampil hanya untuk
 * operator dan super_admin. Tidak ada query tabel di sini; semuanya lewat
 * Service.
 */
class PeringatanPeriodeAkademik extends Widget
{
    protected static ?int $sort = -9;

    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.peringatan-periode-akademik';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! ($user->isSuperAdmin() || $user->hasRole(Peran::Operator->value))) {
            return false;
        }

        return self::semesterSegeraBerakhir() !== null || self::hariIniHariKerjaTanpaSemester();
    }

    public static function semesterSegeraBerakhir(): ?Semester
    {
        return app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir();
    }

    public static function hariIniHariKerjaTanpaSemester(): bool
    {
        return app(JadwalPresensi::class)->hariKerjaTanpaSemester(app(WaktuSekolah::class)->hariIni());
    }
}
