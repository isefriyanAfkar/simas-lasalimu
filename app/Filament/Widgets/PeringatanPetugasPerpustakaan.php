<?php

namespace App\Filament\Widgets;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Peringatan di dasbor admin: belum ada Petugas Perpustakaan yang aktif,
 * sehingga buku belum bisa dikelola dan belum ada yang meminjamkan. Tampil
 * hanya untuk operator dan super_admin. Tidak ada query tabel di sini;
 * semuanya lewat Service.
 */
class PeringatanPetugasPerpustakaan extends Widget
{
    protected static ?int $sort = -7;

    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.peringatan-petugas-perpustakaan';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! ($user->isSuperAdmin() || $user->hasRole(Peran::Operator->value))) {
            return false;
        }

        return ! app(PetugasPerpustakaan::class)->adaPetugas();
    }
}
