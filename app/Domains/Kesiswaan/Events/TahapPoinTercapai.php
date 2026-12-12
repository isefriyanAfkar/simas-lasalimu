<?php

namespace App\Domains\Kesiswaan\Events;

use App\Domains\Kesiswaan\Enums\TahapPoin;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Seorang siswa mencapai sebuah tahap tata tertib di tahun ajaran itu:
 * tindak lanjutnya baru DIBUAT atau DIAKTIFKAN KEMBALI (bukan saat gugur).
 * Dipancarkan oleh TahapanPoin di dalam transaksi penulisan poin, tetapi
 * baru sampai ke pendengar setelah transaksi itu commit; kalau di-rollback,
 * event dibuang. Tidak memuat rincian pelanggaran.
 */
class TahapPoinTercapai implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $tindakLanjutPoinId,
        public readonly int $siswaId,
        public readonly int $tahunAjaranId,
        public readonly TahapPoin $tahap,
        public readonly int $total,
    ) {}
}
