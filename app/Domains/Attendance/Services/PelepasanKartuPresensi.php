<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\People\Services\PelepasanKartu;
use InvalidArgumentException;

/**
 * Isi kontrak PelepasanKartu dari People (diikat di AppServiceProvider):
 * menerjemahkan status keluar menjadi alasan nonaktif kartu dan keterangan
 * otomatis, lalu menyerahkan penulisannya ke KartuPresensiService, satu-
 * satunya penulis kartu. Tidak punya transaksi sendiri; berjalan di dalam
 * transaksi ubahStatus yang memanggilnya.
 */
class PelepasanKartuPresensi implements PelepasanKartu
{
    public function __construct(private KartuPresensiService $kartuPresensi) {}

    public function lepasKartuSiswa(User $pelaku, Siswa $siswa, StatusSiswa $status): int
    {
        $alasan = match ($status) {
            StatusSiswa::Lulus => AlasanNonaktifKartu::Lulus,
            StatusSiswa::MutasiKeluar => AlasanNonaktifKartu::MutasiKeluar,
            StatusSiswa::Keluar => AlasanNonaktifKartu::Keluar,
            StatusSiswa::Aktif => throw new InvalidArgumentException('Status aktif tidak melepas kartu.'),
        };

        return $this->kartuPresensi->lepasKartuAktif($pelaku, KelompokPresensi::Siswa, (int) $siswa->getKey(), $alasan, "Dilepas otomatis karena status siswa menjadi {$status->label()}.");
    }

    public function lepasKartuPtk(User $pelaku, Ptk $ptk, StatusPtk $status): int
    {
        $alasan = match ($status) {
            StatusPtk::Mutasi => AlasanNonaktifKartu::Mutasi,
            StatusPtk::Pensiun => AlasanNonaktifKartu::Pensiun,
            StatusPtk::Berhenti => AlasanNonaktifKartu::Berhenti,
            StatusPtk::Aktif => throw new InvalidArgumentException('Status aktif tidak melepas kartu.'),
        };

        return $this->kartuPresensi->lepasKartuAktif($pelaku, KelompokPresensi::Ptk, (int) $ptk->getKey(), $alasan, "Dilepas otomatis karena status guru/staf menjadi {$status->label()}.");
    }
}
