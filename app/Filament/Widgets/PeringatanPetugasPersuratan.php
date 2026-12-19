<?php

namespace App\Filament\Widgets;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Services\PetugasPersuratan;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Peringatan di dasbor admin: belum ada Petugas Persuratan yang aktif,
 * sehingga surat keluar belum bisa disusun dan surat masuk belum bisa
 * dicatat. Tampil hanya untuk operator dan super_admin. Tidak ada query
 * tabel di sini; semuanya lewat Service.
 */
class PeringatanPetugasPersuratan extends Widget
{
    protected static ?int $sort = -8;

    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.peringatan-petugas-persuratan';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! ($user->isSuperAdmin() || $user->hasRole(Peran::Operator->value))) {
            return false;
        }

        return ! app(PetugasPersuratan::class)->adaPetugas();
    }
}
