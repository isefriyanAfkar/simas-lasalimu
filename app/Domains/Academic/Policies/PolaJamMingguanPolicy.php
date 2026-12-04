<?php

namespace App\Domains\Academic\Policies;

use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Foundation\Models\User;

/**
 * The weekly lesson schedule follows the lesson time pattern permissions
 * (PeranDanIzinSeeder::POLA_JAM_PERMISSIONS), as the weekly attendance times
 * follow WaktuPresensi's: seeing it needs ViewAny:PolaJam, scheduling and
 * cancelling a version Update:PolaJam. Versions are never deleted by hand;
 * cancelling one goes through PolaJamMingguanService.
 *
 * A super_admin passes every ability through Shield's Gate::before.
 */
class PolaJamMingguanPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:PolaJam');
    }

    /**
     * Scheduling a new version (Atur jadwal).
     */
    public function create(User $authUser): bool
    {
        return $authUser->can('Update:PolaJam');
    }

    /**
     * Also covers cancelling a scheduled version.
     */
    public function update(User $authUser, PolaJamMingguan $polaJamMingguan): bool
    {
        return $authUser->can('Update:PolaJam');
    }

    public function delete(User $authUser, PolaJamMingguan $polaJamMingguan): bool
    {
        return false;
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
