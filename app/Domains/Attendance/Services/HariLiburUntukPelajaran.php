<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Services\HariLiburPelajaran;
use App\Domains\Attendance\Models\HariLibur;

/**
 * The holidays for the lesson schedule (App\Domains\Academic\Services\
 * JamPelajaran), bound in AppServiceProvider. Unlike JadwalPresensi, which
 * asks per group, every holiday counts here: one for staff only stops the
 * lessons too, because nobody would teach or fill the class journal. Of
 * overlapping holidays the one that starts first is named. Reads only.
 */
class HariLiburUntukPelajaran implements HariLiburPelajaran
{
    public function liburPada(string $tanggal): ?string
    {
        return HariLibur::query()
            ->whereDate('tanggal_mulai', '<=', $tanggal)
            ->whereDate('tanggal_selesai', '>=', $tanggal)
            ->orderBy('tanggal_mulai')
            ->orderBy('id')
            ->value('nama');
    }
}
