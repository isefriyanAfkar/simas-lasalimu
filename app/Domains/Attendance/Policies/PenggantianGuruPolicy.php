<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Foundation\Models\User;

/**
 * Policy tulisan tangan. GuruPenggantiResource dikecualikan dari Shield di
 * config/filament-shield.php; izinnya dibuat PeranDanIzinSeeder (operator
 * dan petugas presensi memegangnya). View ikut ViewAny. Penunjukan tidak
 * pernah diubah: salah tunjuk dibatalkan (Delete) lalu ditunjuk ulang.
 * Super_admin lolos setiap kemampuan lewat Gate::before milik Shield.
 */
class PenggantianGuruPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:PenggantianGuru');
    }

    public function view(User $authUser, PenggantianGuru $penggantianGuru): bool
    {
        return $authUser->can('ViewAny:PenggantianGuru');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:PenggantianGuru');
    }

    public function update(User $authUser, PenggantianGuru $penggantianGuru): bool
    {
        return false;
    }

    public function delete(User $authUser, PenggantianGuru $penggantianGuru): bool
    {
        return $authUser->can('Delete:PenggantianGuru');
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
