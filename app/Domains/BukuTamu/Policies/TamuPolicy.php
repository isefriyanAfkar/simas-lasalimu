<?php

namespace App\Domains\BukuTamu\Policies;

use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\BukuTamu\Services\HakBukuTamu;
use App\Domains\Foundation\Models\User;

/**
 * Hak atas baris buku tamu, dari HakBukuTamu. Tidak ada hapus.
 */
class TamuPolicy
{
    public function __construct(private HakBukuTamu $hak) {}

    public function viewAny(User $user): bool
    {
        return $this->hak->bolehMelihat($user);
    }

    public function view(User $user, Tamu $tamu): bool
    {
        return $this->hak->bolehMelihat($user);
    }

    public function update(User $user, Tamu $tamu): bool
    {
        return $this->hak->bolehMengelola($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, Tamu $tamu): bool
    {
        return false;
    }
}
