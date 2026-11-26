<?php

namespace App\Domains\Academic\Policies;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy. KelompokMapelPilihanResource is excluded from Shield in
 * config/filament-shield.php, so `shield:generate` never overwrites this
 * file. Permissions are created by PeranDanIzinSeeder; the operator gets
 * every one. update covers changing a group and its members.
 *
 * A super_admin passes every ability through Shield's Gate::before.
 */
class KelompokMapelPilihanPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:KelompokMapelPilihan');
    }

    public function view(User $authUser, KelompokMapelPilihan $kelompok): bool
    {
        return $authUser->can('View:KelompokMapelPilihan');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:KelompokMapelPilihan');
    }

    public function update(User $authUser, KelompokMapelPilihan $kelompok): bool
    {
        return $authUser->can('Update:KelompokMapelPilihan');
    }

    public function delete(User $authUser, KelompokMapelPilihan $kelompok): bool
    {
        return $authUser->can('Delete:KelompokMapelPilihan');
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
