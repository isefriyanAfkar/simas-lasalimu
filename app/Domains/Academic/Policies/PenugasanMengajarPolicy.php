<?php

namespace App\Domains\Academic\Policies;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy. PenugasanMengajarResource is excluded from Shield in
 * config/filament-shield.php, so `shield:generate` never overwrites this
 * file. Permissions are created by PeranDanIzinSeeder; the operator gets
 * every one. update covers changing the JP and ending an assignment.
 *
 * A super_admin passes every ability through Shield's Gate::before.
 */
class PenugasanMengajarPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:PenugasanMengajar');
    }

    public function view(User $authUser, PenugasanMengajar $penugasan): bool
    {
        return $authUser->can('View:PenugasanMengajar');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:PenugasanMengajar');
    }

    public function update(User $authUser, PenugasanMengajar $penugasan): bool
    {
        return $authUser->can('Update:PenugasanMengajar');
    }

    public function delete(User $authUser, PenugasanMengajar $penugasan): bool
    {
        return $authUser->can('Delete:PenugasanMengajar');
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
