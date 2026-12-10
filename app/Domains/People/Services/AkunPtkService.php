<?php

namespace App\Domains\People\Services;

use App\Domains\Foundation\Enums\KertasKartuAkun;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KartuAkunService;
use App\Domains\Foundation\Services\UserService;
use App\Domains\People\Enums\PilihanAkunPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;

/**
 * Kartu akun massal untuk guru dan staf (layar Guru dan Staf). Hanya PTK
 * berstatus Aktif yang dipertimbangkan. Akun yang tidak bisa diberi kartu
 * (akun perangkat presensi, akun nonaktif, akun pelaku sendiri, akun yang
 * tidak boleh diatur pelaku, atau tendik tanpa panel) dilewati dengan
 * alasannya, menurut UserService::alasanTanpaKartu. Penggantian kata sandi
 * dan PDF-nya dikerjakan KartuAkunService.
 */
class AkunPtkService
{
    public function __construct(
        private readonly UserService $userService,
        private readonly KartuAkunService $kartuAkunService,
    ) {}

    /**
     * Akun yang akan diberi kartu untuk pilihan ini, akun yang dilewati
     * beserta alasannya, jumlah akun yang sudah aktif dipakai (pernah masuk
     * dan tidak sedang memakai kartu), dan tanggal cetak kartu yang masih
     * berlaku. Urut nama.
     *
     * @param  list<int>  $ptkIds  dipakai hanya untuk pilihan PerOrang
     */
    public function rencana(User $pelaku, PilihanAkunPtk $pilihan, array $ptkIds = []): RencanaKartuAkun
    {
        $akun = [];
        $dilewati = [];
        $sudahPernahMasuk = 0;
        $kartuMasihBerlaku = [];

        foreach ($this->ptkAktif($pilihan, $ptkIds) as $ptk) {
            $user = $ptk->user;
            $user->setRelation('ptk', $ptk);

            if ($pilihan === PilihanAkunPtk::BelumPernahMasuk && $user->terakhir_masuk_pada !== null) {
                continue;
            }

            $alasan = $this->userService->alasanTanpaKartu($pelaku, $user);

            if ($alasan !== null) {
                $dilewati[] = ['nama' => $ptk->nama_lengkap, 'alasan' => $alasan];

                continue;
            }

            $akun[] = $user;
            $tanggalCetak = $this->userService->tanggalCetakKartuMasihBerlaku($user);

            if ($tanggalCetak !== null) {
                $kartuMasihBerlaku[] = $tanggalCetak;
            } elseif ($user->terakhir_masuk_pada !== null && ! $user->harus_ganti_kata_sandi) {
                $sudahPernahMasuk++;
            }
        }

        return new RencanaKartuAkun($akun, $dilewati, $sudahPernahMasuk, $kartuMasihBerlaku);
    }

    /**
     * Mencetak kartu untuk akun di rencana pilihan ini. Pelaku wajib memegang
     * izin AturUlangMassal:User. Untuk pilihan "yang belum pernah masuk",
     * syarat itu diperiksa ulang pada baris yang dikunci.
     *
     * @param  list<int>  $ptkIds  dipakai hanya untuk pilihan PerOrang
     *
     * @throws AuthorizationException
     */
    public function cetak(User $pelaku, PilihanAkunPtk $pilihan, array $ptkIds, KertasKartuAkun $kertas): string
    {
        if (! $pelaku->can('AturUlangMassal:User')) {
            throw new AuthorizationException('Anda tidak boleh mencetak kartu akun massal.');
        }

        $rencana = $this->rencana($pelaku, $pilihan, $ptkIds);

        return $this->kartuAkunService->cetakBanyak($pelaku, $rencana->akun, $kertas, [
            'pilihan' => $pilihan->label(),
            'dilewati' => count($rencana->dilewati),
        ], $pilihan === PilihanAkunPtk::BelumPernahMasuk);
    }

    /**
     * Pilihan untuk "Pilih orangnya": PTK aktif, "Nama lengkap (username)",
     * urut nama.
     *
     * @return array<int, string>
     */
    public function pilihanPtk(): array
    {
        $pilihan = [];

        foreach ($this->ptkAktif(PilihanAkunPtk::Semua, []) as $ptk) {
            $pilihan[$ptk->id] = "{$ptk->nama_lengkap} ({$ptk->user->username})";
        }

        return $pilihan;
    }

    /**
     * @param  list<int>  $ptkIds
     * @return Collection<int, Ptk>
     */
    private function ptkAktif(PilihanAkunPtk $pilihan, array $ptkIds): Collection
    {
        return Ptk::query()
            ->select('ptk.*')
            ->join('users', 'users.id', '=', 'ptk.user_id')
            ->where('ptk.status', StatusPtk::Aktif)
            ->when($pilihan === PilihanAkunPtk::PerOrang, fn ($query) => $query->whereIn('ptk.id', $ptkIds))
            ->with('user.roles')
            ->orderBy('users.name')
            ->orderBy('ptk.id')
            ->get();
    }
}
