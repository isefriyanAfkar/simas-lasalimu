<?php

namespace App\Domains\BukuTamu\Services;

use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\Foundation\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pembaca daftar tamu untuk layar. Penonton yang tidak berhak mendapat
 * kueri kosong. Semua saringan memakai parameter terikat.
 */
class DaftarTamu
{
    public function __construct(private HakBukuTamu $hak) {}

    /**
     * @return Builder<Tamu>
     */
    public function query(User $penonton): Builder
    {
        $query = Tamu::query();

        if (! $this->hak->bolehMelihat($penonton)) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }
}
