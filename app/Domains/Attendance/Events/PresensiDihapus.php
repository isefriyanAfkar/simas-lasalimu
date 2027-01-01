<?php

namespace App\Domains\Attendance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Catatan presensi gerbang siswa pada $tanggal dihapus (alpa otomatis yang
 * dibatalkan karena hari itu menjadi libur, tanpa pelajaran, atau hari
 * skorsing; catatan izin atau sakit yang ditarik karena permohonannya
 * dibatalkan). Dipancarkan sekali per penghapusan, hanya kalau ada baris
 * siswa yang terhapus; untuk PTK tidak dipancarkan. Baru dipancarkan sesudah
 * transaksi di-commit, dan tidak sama sekali kalau di-rollback. Pendengarnya
 * sinkron di Kesiswaan (HitungUlangPoinOtomatis, poin otomatis) yang
 * menghitung ulang poin alpa dan terlambat per siswa pada tanggal itu.
 */
final class PresensiDihapus implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  string  $tanggal  Y-m-d
     * @param  list<int>  $siswaId
     */
    public function __construct(
        public readonly string $tanggal,
        public readonly array $siswaId,
    ) {}
}
