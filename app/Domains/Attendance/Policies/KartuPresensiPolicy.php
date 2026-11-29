<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy. KartuPresensiResource is excluded from Shield in
 * config/filament-shield.php. Permissions are created by PeranDanIzinSeeder
 * (operator and Petugas Presensi hold them). Update covers deactivating and
 * replacing a card. A card is never deleted. A super_admin passes every
 * ability through Shield's Gate::before.
 */
class KartuPresensiPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:KartuPresensi');
    }

    public function view(User $authUser, KartuPresensi $kartu): bool
    {
        return $authUser->can('View:KartuPresensi');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:KartuPresensi');
    }

    public function update(User $authUser, KartuPresensi $kartu): bool
    {
        return $authUser->can('Update:KartuPresensi');
    }

    public function delete(User $authUser, KartuPresensi $kartu): bool
    {
        return false;
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
