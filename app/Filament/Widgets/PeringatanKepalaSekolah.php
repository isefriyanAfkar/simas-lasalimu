<?php

namespace App\Filament\Widgets;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Peringatan di dasbor admin: kepala sekolah di Pengaturan Sekolah bukan
 * guru aktif, sehingga tidak bisa membuka panel guru untuk melihat E-POIN.
 * Tampil hanya untuk operator dan super_admin, dan hanya kalau kepala
 * sekolah sudah diisi. Tidak ada query tabel di sini; semuanya lewat
 * Service.
 */
class PeringatanKepalaSekolah extends Widget
{
    protected static ?int $sort = -9;

    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.peringatan-kepala-sekolah';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! ($user->isSuperAdmin() || $user->hasRole(Peran::Operator->value))) {
            return false;
        }

        return app(PengaturanSekolahService::class)->kepalaSekolahBukanGuruAktif();
    }
}
