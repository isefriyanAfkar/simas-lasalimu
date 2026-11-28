<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Foundation\Models\User;

/**
 * Hand-written policy. PengecualianWaktuPresensiResource is excluded from
 * Shield in config/filament-shield.php, so `shield:generate` never
 * overwrites this file. Permissions are created by PeranDanIzinSeeder. A
 * super_admin passes every ability through Shield's Gate::before.
 */
class PengecualianWaktuPresensiPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:PengecualianWaktuPresensi');
    }

    public function view(User $authUser, PengecualianWaktuPresensi $pengecualian): bool
    {
        return $authUser->can('View:PengecualianWaktuPresensi');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:PengecualianWaktuPresensi');
    }

    public function update(User $authUser, PengecualianWaktuPresensi $pengecualian): bool
    {
        return $authUser->can('Update:PengecualianWaktuPresensi');
    }

    public function delete(User $authUser, PengecualianWaktuPresensi $pengecualian): bool
    {
        return $authUser->can('Delete:PengecualianWaktuPresensi');
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
