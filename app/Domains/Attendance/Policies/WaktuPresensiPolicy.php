<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy for the weekly attendance times, which are dated
 * versions (WaktuPresensiService). Update:WaktuPresensi covers every
 * change: scheduling a new version (a new row, made by the Service), and
 * cancelling (deleting) a version that has not started yet (Batalkan). The
 * create and delete abilities stay false, so no screen creates or deletes
 * a row directly; the dates that may still change are guarded by the
 * Service. Update also covers the attendance settings
 * (PengaturanPresensiService). Permissions are created by
 * PeranDanIzinSeeder. A super_admin passes every ability through Shield's
 * Gate::before.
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
