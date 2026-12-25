<?php

namespace App\Domains\BukuTamu\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanBukuTamu;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Membuka atau menutup formulir publik buku tamu. Hanya
 * Update:PengaturanBukuTamu (operator; super admin lewat Gate::before).
 * Perubahan dicatat di log "buku-tamu"; simpan tanpa perubahan tidak
 * mencatat apa pun.
 */
class PengaturanBukuTamuService
{
    /**
     * @throws AuthorizationException
     */
    public function aturFormulir(User $pelaku, bool $dibuka): void
    {
        if (! $pelaku->status_aktif || ! $pelaku->can('Update:PengaturanBukuTamu')) {
            throw new AuthorizationException('Anda tidak boleh mengubah pengaturan buku tamu.');
        }

        DB::transaction(function () use ($pelaku, $dibuka): void {
            $pengaturan = app(PengaturanBukuTamu::class);
            $pengaturan->refresh();

            if ($pengaturan->formulir_dibuka === $dibuka) {
                return;
            }

            $pengaturan->formulir_dibuka = $dibuka;
            $pengaturan->save();

            activity(BukuTamuService::LOG_NAME)->causedBy($pelaku)->event('pengaturan_buku_tamu_diubah')
                ->withProperties(['old' => ['formulir_dibuka' => ! $dibuka], 'attributes' => ['formulir_dibuka' => $dibuka]])
                ->log($dibuka ? 'Formulir buku tamu dibuka' : 'Formulir buku tamu ditutup sementara');
        });
    }
}
