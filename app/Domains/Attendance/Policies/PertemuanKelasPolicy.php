<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;

/**
 * Policy tulisan tangan untuk jurnal mengajar; tidak ada resource Shield,
 * dan hak diturunkan dari data. Jurnal ditulis lewat JurnalMengajarService,
 * yang memeriksa pengisinya sendiri. super_admin lolos semua lewat
 * Gate::before Shield.
 */
class PertemuanKelasPolicy
{
    public function __construct(private PertemuanGuru $pertemuanGuru) {}

    /**
     * Foto bukti boleh dilihat akun aktif yang menjadi operator, guru yang
     * mengisi jurnal itu, atau guru blok itu pada tanggalnya (rekan team
     * teaching, guru kelompok) menurut PertemuanGuru.
     */
    public function lihatFoto(User $user, PertemuanKelas $jurnal): bool
    {
        if (! $user->status_aktif) {
            return false;
        }

        if ($user->hasRole(Peran::Operator->value)) {
            return true;
        }

        $ptk = $user->ptk;

        if ($ptk === null) {
            return false;
        }

        if ((int) $jurnal->ptk_id === (int) $ptk->getKey()) {
            return true;
        }

        $kunci = PertemuanGuru::kunciJurnal($jurnal);

        foreach ($this->pertemuanGuru->pada($ptk, $jurnal->tanggal->toDateString())->blok as $blok) {
            if ($blok->kunci() === $kunci) {
                return true;
            }
        }

        return false;
    }
}
