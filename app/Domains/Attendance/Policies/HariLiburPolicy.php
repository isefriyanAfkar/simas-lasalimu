<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy. HariLiburResource is excluded from Shield in
 * config/filament-shield.php, so `shield:generate` never overwrites this
 * file. Permissions are created by PeranDanIzinSeeder. A super_admin passes
 * every ability through Shield's Gate::before.
 */
class HariLiburPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:HariLibur');
    }

    public function view(User $authUser, HariLibur $hariLibur): bool
    {
        return $authUser->can('View:HariLibur');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:HariLibur');
    }

    public function update(User $authUser, HariLibur $hariLibur): bool
    {
        return $authUser->can('Update:HariLibur');
    }

    public function delete(User $authUser, HariLibur $hariLibur): bool
    {
        return $authUser->can('Delete:HariLibur');
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
