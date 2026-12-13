<?php

namespace App\Domains\Kesiswaan\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Skorsing seorang siswa dijatuhkan atau dibatalkan, dengan rentang
 * tanggalnya (Y-m-d, kedua ujung termasuk). Dipancarkan oleh
 * SkorsingService di dalam transaksi, tetapi baru sampai ke pendengar
 * setelah transaksi itu commit; kalau di-rollback, event dibuang. Tidak
 * memuat catatan atau alasan. Didengar sinkron oleh
 * HitungUlangPoinOtomatis::saatSkorsingBerubah (poin otomatis).
 */
class SkorsingBerubah implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $siswaId,
        public readonly string $mulai,
        public readonly string $selesai,
    ) {}
}
