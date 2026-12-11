<?php

namespace App\Domains\People\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;

/**
 * Pelepasan kartu presensi saat siswa atau guru/staf keluar, tanpa membuat
 * People bergantung pada domain yang menyimpan kartu. Attendance yang
 * mengisinya (App\Domains\Attendance\Services\PelepasanKartuPresensi, diikat
 * di AppServiceProvider). Dipanggil SiswaService::ubahStatus dan
 * PtkService::ubahStatus di dalam transaksi ubahStatus yang sama, sesudah
 * baris orang itu terkunci; aktif kembali tidak memulihkan kartu.
 */
interface PelepasanKartu
{
    /**
     * Melepas (menonaktifkan) semua kartu aktif $siswa, RFID dan QR, karena
     * statusnya menjadi $status, dan mencatatnya di log presensi atas nama
     * $pelaku. Harus dipanggil di dalam transaksi.
     *
     * @return int jumlah kartu yang dilepas
     */
    public function lepasKartuSiswa(User $pelaku, Siswa $siswa, StatusSiswa $status): int;

    /**
     * Sama seperti lepasKartuSiswa, untuk guru/staf.
     *
     * @return int jumlah kartu yang dilepas
     */
    public function lepasKartuPtk(User $pelaku, Ptk $ptk, StatusPtk $status): int;
}
