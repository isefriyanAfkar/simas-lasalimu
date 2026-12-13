<?php

namespace App\Domains\Attendance\Events;

use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Catatan presensi harian ditulis: masuk atau pulang dari scan, alpa dari
 * penutupan harian, entri manual, atau koreksi. Baru dipancarkan sesudah
 * transaksi di-commit, dan tidak sama sekali kalau di-rollback. Pendengarnya
 * sinkron di Kesiswaan (HitungUlangPoinOtomatis, poin otomatis; catatan
 * PTK diabaikan). Modul pemberitahuan orang tua kelak ikut mendengar.
 */
final class PresensiTercatat implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $presensiHarianId,
        public readonly JenisKejadianPresensi $jenis,
    ) {}
}
