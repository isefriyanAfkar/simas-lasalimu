<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\Hari;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\WaktuPresensi;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one way to read which attendance times hold for a group on a date.
 * In this order:
 * 1. a holiday for everyone or for that group (HariLibur, both ends of its
 *    range included): no attendance that day;
 * 2. a time exception for that date and group (PengecualianWaktuPresensi):
 *    its times, even on a day the week marks as no school day;
 * 3. the group's weekly times for that day of the week (WaktuPresensi),
 *    when it is a school day.
 * Reads only; never locks.
 */
class JadwalPresensi
{
    /**
     * The earliest arrival opening (mulai_masuk, "06:00:00") of today's
     * school day over both groups, or null when neither has school today.
     * A change that takes effect "today" is only allowed before it.
     */
    public function bukaHariIni(): ?string
    {
        $hariIni = app(WaktuSekolah::class)->hariIni();
        $buka = null;

        foreach (KelompokPresensi::cases() as $kelompok) {
            $jam = $this->untuk($kelompok, $hariIni)->jam;

            if ($jam !== null && ($buka === null || $jam->mulaiMasuk < $buka)) {
                $buka = $jam->mulaiMasuk;
            }
        }

        return $buka;
    }

    /**
     * @param  string  $tanggal  Y-m-d, a date on the school's clock
     */
    public function untuk(KelompokPresensi $kelompok, string $tanggal): JadwalHarian
    {
        $libur = HariLibur::query()
            ->whereDate('tanggal_mulai', '<=', $tanggal)
            ->whereDate('tanggal_selesai', '>=', $tanggal)
            ->where(fn (Builder $query): Builder => $query->whereNull('kelompok')->orWhere('kelompok', $kelompok->value))
            ->orderBy('tanggal_mulai')
            ->orderBy('id')
            ->first();

        if ($libur !== null) {
            return new JadwalHarian($tanggal, $kelompok, null, libur: $libur);
        }

        $pengecualian = PengecualianWaktuPresensi::query()
            ->whereDate('tanggal', $tanggal)
            ->where('kelompok', $kelompok->value)
            ->first();

        if ($pengecualian !== null) {
            return new JadwalHarian($tanggal, $kelompok, new JamPresensi($pengecualian->mulai_masuk, $pengecualian->batas_masuk, $pengecualian->mulai_pulang, $pengecualian->batas_pulang), pengecualian: $pengecualian);
        }

        $waktu = WaktuPresensi::query()
            ->where('kelompok', $kelompok->value)
            ->where('hari', Hari::dari($tanggal)->value)
            ->sole();

        if (! $waktu->hari_sekolah) {
            return new JadwalHarian($tanggal, $kelompok, null);
        }

        return new JadwalHarian($tanggal, $kelompok, new JamPresensi((string) $waktu->mulai_masuk, (string) $waktu->batas_masuk, (string) $waktu->mulai_pulang, (string) $waktu->batas_pulang));
    }
}
