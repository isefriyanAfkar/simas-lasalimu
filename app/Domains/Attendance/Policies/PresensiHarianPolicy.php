<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy. PresensiHarianResource is excluded from Shield in
 * config/filament-shield.php. Create is a manual entry, Update a
 * correction; a daily record is never deleted. Permissions are created by
 * PeranDanIzinSeeder (operator and Petugas Presensi hold them; a device
 * holds only Pindai). A super_admin passes every ability through Shield's
 * Gate::before.
 */
class PresensiHarianPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:PresensiHarian');
    }

    public function view(User $authUser, PresensiHarian $presensiHarian): bool
    {
        return $authUser->can('View:PresensiHarian');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:PresensiHarian');
    }

    public function update(User $authUser, PresensiHarian $presensiHarian): bool
    {
        return $authUser->can('Update:PresensiHarian');
    }

    public function delete(User $authUser, PresensiHarian $presensiHarian): bool
    {
        return false;
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
