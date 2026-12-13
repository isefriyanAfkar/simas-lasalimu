<?php

namespace App\Domains\Attendance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Status kehadiran kelas (hadir, alpa, bolos, dan lainnya) satu siswa atau
 * lebih pada $tanggal mungkin berubah: barisnya di kehadiran_kelas dibuat,
 * diubah, atau dihapus, baik oleh guru yang menyimpan jurnal, oleh
 * penutupan jurnal, maupun oleh penyesuaian dengan gerbang. Dipancarkan
 * sekali per pemanggilan Service (bukan per baris), dan hanya kalau ada
 * siswa yang barisnya ditulis. Baru dipancarkan sesudah transaksi
 * di-commit, dan tidak sama sekali kalau di-rollback. Pendengarnya sinkron
 * di Kesiswaan (HitungUlangPoinOtomatis, poin otomatis) yang menghitung
 * ulang poin alpa, terlambat, dan bolos per siswa pada tanggal itu.
 */
final class KehadiranKelasBerubah implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  string  $tanggal  Y-m-d
     * @param  list<int>  $siswaId  unik dan terurut
     */
    public function __construct(
        public readonly string $tanggal,
        public readonly array $siswaId,
    ) {}
}
