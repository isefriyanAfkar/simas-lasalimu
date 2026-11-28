<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard as BaseDashboard;

/**
 * Filament's dashboard, closed to a device account (perangkat_presensi):
 * the gate laptop opens only the attendance kiosk. Excluded from Shield's
 * page permissions.
 */
class Dashboard extends BaseDashboard
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && ! $user->adalahPerangkatPresensi();
    }
}
