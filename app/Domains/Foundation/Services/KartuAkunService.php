<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\AksiPengguna;
use App\Domains\Foundation\Enums\KertasKartuAkun;
use App\Domains\Foundation\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Mencetak kartu akun: kata sandi sementara dibuat dan PDF kartunya
 * disusun dalam satu transaksi. Kalau PDF gagal dibuat, penggantian kata
 * sandi ikut dibatalkan, sehingga tidak ada akun yang terkunci tanpa kartu.
 * Kata sandi sementara hanya ada di PDF yang dikembalikan; tidak disimpan
 * dan tidak dicatat di mana pun.
 */
class KartuAkunService
{
    public function __construct(
        private readonly UserService $userService,
        private readonly PdfKartuAkun $pdfKartuAkun,
    ) {}

    /**
     * Kartu satu akun dari Kelola Pengguna. Pelaku wajib boleh mengubah akun
     * itu (UserPolicy update).
     *
     * @throws AuthorizationException
     * @throws PelanggaranAturanPengguna kalau akun tidak bisa diberi kartu
     */
    public function cetakSatu(User $pelaku, User $user, KertasKartuAkun $kertas): string
    {
        if (! $pelaku->can('update', $user)) {
            throw new AuthorizationException('Anda tidak boleh membuat kartu akun untuk pengguna ini.');
        }

        return DB::transaction(fn (): string => $this->pdfKartuAkun->buat(
            [$this->userService->buatKataSandiSementara($pelaku, $user)],
            $kertas,
        ));
    }

    /**
     * Kartu banyak akun sekaligus. Pelaku wajib memegang izin
     * AturUlangMassal:User. Selain log per akun dari UserService, dicatat
     * satu log "Kartu akun dicetak" berisi ringkasan pilihan, jumlah akun,
     * dan kertas. Dengan $hanyaBelumPernahMasuk, akun yang ternyata sudah
     * masuk sesudah daftarnya disusun membatalkan seluruh cetak.
     *
     * @param  list<User>  $akun
     * @param  array<string, int|string>  $ringkasan
     *
     * @throws AuthorizationException
     * @throws PelanggaranAturanPengguna kalau daftar akun kosong atau salah satu akun tidak bisa diberi kartu
     */
    public function cetakBanyak(User $pelaku, array $akun, KertasKartuAkun $kertas, array $ringkasan, bool $hanyaBelumPernahMasuk = false): string
    {
        if (! $pelaku->can('AturUlangMassal:User')) {
            throw new AuthorizationException('Anda tidak boleh mencetak kartu akun massal.');
        }

        if ($akun === []) {
            throw new PelanggaranAturanPengguna('Tidak ada akun yang bisa diberi kartu.');
        }

        return DB::transaction(function () use ($pelaku, $akun, $kertas, $ringkasan, $hanyaBelumPernahMasuk): string {
            $kartu = $this->userService->buatKataSandiSementaraBanyak($pelaku, $akun, $hanyaBelumPernahMasuk);
            $pdf = $this->pdfKartuAkun->buat($kartu, $kertas);

            activity('pengguna')
                ->causedBy($pelaku)
                ->event(AksiPengguna::KartuAkunDicetak->value)
                ->withChanges(['attributes' => [...$ringkasan, 'jumlah' => count($kartu), 'kertas' => $kertas->name]])
                ->log(AksiPengguna::KartuAkunDicetak->label());

            return $pdf;
        });
    }
}
