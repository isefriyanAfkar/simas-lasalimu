<?php

namespace App\Domains\Academic\Policies;

use App\Domains\Academic\Models\PolaJam;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy. PolaJamResource is excluded from Shield in
 * config/filament-shield.php, so `shield:generate` never overwrites this file.
 * Permissions are created by PeranDanIzinSeeder and given to the operator;
 * Salin pola follows Create. A pattern is deleted one at a time, and only
 * when PolaJamService finds it unused, so there is no bulk delete.
 *
 * A super_admin passes every ability through Shield's Gate::before.
 */
class PolaJamPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:PolaJam');
    }

    public function view(User $authUser, PolaJam $polaJam): bool
    {
        return $authUser->can('View:PolaJam');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:PolaJam');
    }

    public function update(User $authUser, PolaJam $polaJam): bool
    {
        return $authUser->can('Update:PolaJam');
    }

    public function delete(User $authUser, PolaJam $polaJam): bool
    {
        return $authUser->can('Delete:PolaJam');
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
