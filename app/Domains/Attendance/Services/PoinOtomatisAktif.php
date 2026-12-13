<?php

namespace App\Domains\Attendance\Services;

/**
 * Catatan poin otomatis yang masih aktif, yang dibutuhkan pengaturan
 * presensi (PengaturanPresensiService) sebelum tanggal poin otomatis
 * berlaku dimajukan, tanpa membuat Attendance bergantung pada domain yang
 * menyimpannya. Kesiswaan yang mengisinya
 * (App\Domains\Kesiswaan\Services\PoinOtomatisAktifDariPoin, diikat di
 * AppServiceProvider).
 */
interface PoinOtomatisAktif
{
    /**
     * Banyak catatan poin otomatis aktif (belum dibatalkan) bertanggal
     * sebelum $tanggal (Y-m-d), dan tanggal (Y-m-d) catatan terawalnya;
     * terawal null kalau tidak ada. Hanya membaca.
     *
     * @return array{jumlah: int, terawal: string|null}
     */
    public function sebelum(string $tanggal): array;
}
