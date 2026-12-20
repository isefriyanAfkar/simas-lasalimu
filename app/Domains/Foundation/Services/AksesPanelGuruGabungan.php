<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Models\User;

/**
 * Pengikat tunggal kontrak AksesPanelGuru (diikat di AppServiceProvider):
 * membuka panel guru bagi akun yang diizinkan SALAH SATU pengisi bertag
 * "akses-panel-guru" (satu pengisi per modul yang punya petugas bukan
 * guru). Tanpa pengisi, tidak ada akun yang dibuka. Tidak mengenal modul
 * mana pun.
 */
class AksesPanelGuruGabungan implements AksesPanelGuru
{
    /**
     * @param  iterable<AksesPanelGuru>  $pengisi
     */
    public function __construct(private iterable $pengisi) {}

    public function bolehMembuka(User $akun): bool
    {
        foreach ($this->pengisi as $pengisi) {
            if ($pengisi->bolehMembuka($akun)) {
                return true;
            }
        }

        return false;
    }
}
