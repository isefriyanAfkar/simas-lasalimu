<?php

namespace App\Domains\Academic\Policies;

use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy. PeriodeKhususResource is excluded from Shield in
 * config/filament-shield.php, so `shield:generate` never overwrites this file.
 * Permissions are created by PeranDanIzinSeeder and given to the operator.
 * Delete covers periods that have not started; PeriodeKhususService refuses
 * the others. No bulk delete.
 *
 * A super_admin passes every ability through Shield's Gate::before.
 */
class PeriodeKhususPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:PeriodeKhusus');
    }

    public function view(User $authUser, PeriodeKhusus $periodeKhusus): bool
    {
        return $authUser->can('View:PeriodeKhusus');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:PeriodeKhusus');
    }

    public function update(User $authUser, PeriodeKhusus $periodeKhusus): bool
    {
        return $authUser->can('Update:PeriodeKhusus');
    }

    public function delete(User $authUser, PeriodeKhusus $periodeKhusus): bool
    {
        return $authUser->can('Delete:PeriodeKhusus');
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
