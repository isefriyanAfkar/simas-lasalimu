<?php

namespace App\Domains\Kesiswaan\Policies;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Models\AturanPoin;

/**
 * Policy tulisan tangan. AturanPoinResource dikeluarkan dari Shield di
 * config/filament-shield.php, jadi `shield:generate` tidak menimpa file ini.
 * Izin dibuat PeranDanIzinSeeder. Tidak ada izin Delete: butir tidak pernah
 * dihapus, hanya dinonaktifkan. Menonaktifkan dan mengaktifkan mengikuti
 * Update. Butir saldo awal tidak bisa diubah, jadi update ditolak untuknya.
 *
 * super_admin lolos semua kemampuan lewat Gate::before Shield, sebelum
 * Policy dijalankan, jadi aturan saldo awal di atas tidak berlaku untuknya;
 * AturanPoinService tetap menolak mengubah atau menonaktifkan saldo awal.
 */
class AturanPoinPolicy
{
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('ViewAny:AturanPoin');
    }

    public function view(User $authUser, AturanPoin $aturanPoin): bool
    {
        return $authUser->can('View:AturanPoin');
    }

    public function create(User $authUser): bool
    {
        return $authUser->can('Create:AturanPoin');
    }

    /**
     * Juga mencakup menonaktifkan dan mengaktifkan.
     */
    public function update(User $authUser, AturanPoin $aturanPoin): bool
    {
        return $aturanPoin->kode !== AturanPoin::KODE_SALDO_AWAL && $authUser->can('Update:AturanPoin');
    }

    public function delete(User $authUser, AturanPoin $aturanPoin): bool
    {
        return false;
    }

    public function deleteAny(User $authUser): bool
    {
        return false;
    }
}
