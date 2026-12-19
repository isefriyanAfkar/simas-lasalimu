<?php

namespace App\Domains\Persuratan\Policies;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Models\KodeSurat;

/**
 * Policy tulisan tangan. KodeSuratResource dikecualikan dari Shield di
 * config/filament-shield.php, jadi `shield:generate` tidak menimpa berkas
 * ini. Izin dibuat PeranDanIzinSeeder dan hanya diberikan ke operator;
 * petugas persuratan dan guru tidak mengelola kode. Menonaktifkan dan
 * mengaktifkan mengikuti Update.
 *
 * Super admin lolos semua kemampuan lewat Gate::before milik Shield.
 */
class KodeSuratPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:KodeSurat');
    }

    public function view(User $authUser, KodeSurat $kodeSurat): bool
    {
        return $authUser->can('View:KodeSurat');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:KodeSurat');
    }

    /**
     * Juga mencakup menonaktifkan dan mengaktifkan.
     */
    public function update(User $authUser, KodeSurat $kodeSurat): bool
    {
        return $authUser->can('Update:KodeSurat');
    }

    public function delete(User $authUser, KodeSurat $kodeSurat): bool
    {
        return $authUser->can('Delete:KodeSurat');
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
