<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;

/**
 * Policy tulisan tangan untuk jurnal mengajar. Layar Jurnal Mengajar
 * (PertemuanKelasResource) dikecualikan dari Shield di
 * config/filament-shield.php; izinnya dibuat PeranDanIzinSeeder: piket dan
 * operator memegang ViewAny dan IsiAlasan, hanya operator BukaKunci. Foto
 * bukti diturunkan dari data. Jurnal ditulis lewat JurnalMengajarService,
 * yang memeriksa pengisinya sendiri. super_admin lolos semua lewat
 * Gate::before Shield; tombol isi alasan tetap disembunyikan untuk jurnal
 * yang bukan tidak terisi oleh layarnya.
 */
class PertemuanKelasPolicy
{
    public function __construct(private PertemuanGuru $pertemuanGuru) {}

    /**
     * Layar Jurnal Mengajar: piket dan operator.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:PertemuanKelas');
    }

    /**
     * Alasan hanya untuk jam yang ditutup tidak terisi; piket dan operator.
     */
    public function isiAlasan(User $user, PertemuanKelas $jurnal): bool
    {
        return $user->status_aktif && $jurnal->status === StatusPertemuan::TidakTerisi && $user->can('IsiAlasan:PertemuanKelas');
    }

    /**
     * Buka kunci jurnal apa pun: hanya operator.
     */
    public function bukaKunci(User $user, PertemuanKelas $jurnal): bool
    {
        return $user->status_aktif && $user->can('BukaKunci:PertemuanKelas');
    }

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
