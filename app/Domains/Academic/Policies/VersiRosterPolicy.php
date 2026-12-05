<?php

namespace App\Domains\Academic\Policies;

use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Foundation\Models\User;

/**
 * Policy tulisan tangan untuk roster pelajaran. Izinnya dibuat
 * PeranDanIzinSeeder (ROSTER_PERMISSIONS) dan diberikan kepada operator.
 * Create untuk membuat draf; Update untuk mengisi draf, menerbitkan, dan
 * membatalkan versi terjadwal; Delete untuk menghapus draf. Aturan keadaan
 * (draf atau terbit, sudah mulai atau belum) ada di RosterService. Tidak ada
 * hapus massal.
 *
 * super_admin lolos lewat Gate::before milik Shield.
 */
class VersiRosterPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:VersiRoster');
    }

    public function view(User $authUser, VersiRoster $versiRoster): bool
    {
        return $authUser->can('View:VersiRoster');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:VersiRoster');
    }

    public function update(User $authUser, VersiRoster $versiRoster): bool
    {
        return $authUser->can('Update:VersiRoster');
    }

    public function delete(User $authUser, VersiRoster $versiRoster): bool
    {
        return $authUser->can('Delete:VersiRoster');
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
