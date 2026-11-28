<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy for the weekly attendance times. The 14 rows are
 * written by their migration and never created or deleted; Update also
 * covers the attendance settings (PengaturanPresensiService). Permissions
 * are created by PeranDanIzinSeeder. A super_admin passes every ability
 * through Shield's Gate::before.
 */
class WaktuPresensiPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:WaktuPresensi');
    }

    public function update(User $authUser, WaktuPresensi $waktuPresensi): bool
    {
        return $authUser->can('Update:WaktuPresensi');
    }

    public function create(User $authUser): bool
    {
        return false;
    }

    public function delete(User $authUser, WaktuPresensi $waktuPresensi): bool
    {
        return false;
    }
}
