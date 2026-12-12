<?php

namespace App\Filament\Widgets;

use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Peringatan di dasbor admin: semester aktif belum punya guru BK, sehingga
 * pelanggaran dan tindak lanjut poin belum bisa dicatat. Tampil hanya untuk
 * operator dan super_admin, dan hanya kalau ada semester aktif. Tidak ada
 * query tabel di sini; semuanya lewat Service.
 */
class PeringatanGuruBk extends Widget
{
    protected static ?int $sort = -10;

    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.peringatan-guru-bk';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! ($user->isSuperAdmin() || $user->hasRole(Peran::Operator->value))) {
            return false;
        }

        return app(PeriodeAkademik::class)->semesterAktif() !== null
            && ! app(PetugasKesiswaan::class)->adaGuruBk();
    }
}
