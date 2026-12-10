<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\WaktuSekolah;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one way to read which attendance times hold for a group on a date.
 * In this order:
 * 1. a holiday for everyone or for that group (HariLibur, both ends of its
 *    range included): no attendance that day;
 * 2. a time exception for that date and group (PengecualianWaktuPresensi):
 *    its times, even on a day the week marks as no school day;
 * 3. the group's weekly times for that day of the week (WaktuPresensi) in
 *    the version in force on that date (versiMingguan), when it is a school
 *    day. So a past date keeps the weekly times that held on it.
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
     * Tanggal paling awal presensi gerbang secara keseluruhan boleh mulai
     * berlaku (PengaturanPresensi::mulai_berlaku, Y-m-d): hari ini selama
     * belum ada kelompok yang dibuka hari ini (bukaHariIni; juga kalau hari
     * ini tidak ada sekolah), selain itu besok.
     */
    public function mulaiBerlakuTerawal(): string
    {
        $sekarang = app(WaktuSekolah::class)->sekarang();
        $buka = $this->bukaHariIni();

        return $buka === null || $sekarang->format('H:i') < substr($buka, 0, 5)
            ? $sekarang->toDateString()
            : $sekarang->addDay()->toDateString();
    }

    /**
     * Tanggal paling awal versi mingguan baru sebuah kelompok dan hari
     * dalam pekan boleh berlaku (Y-m-d). Hari ini boleh, kecuali hari ini
     * memang hari itu, jadwal hari ini kelompok itu memakai versi mingguan
     * (bukan libur dan bukan pengecualian waktu), dan salah satu:
     * - presensi kelompok itu hari ini sudah dibuka (menit Mulai masuk
     *   sudah tiba);
     * - jam baru ($jamBaru, null kalau bukan hari sekolah) akan sudah
     *   dibuka saat ini juga.
     * Dalam dua keadaan itu paling cepat besok. Kelompok lain, hari lain
     * dalam pekan, libur, dan pengecualian hari ini tidak menghalangi,
     * karena versi baru tidak mengubah apa pun yang sudah dibuka.
     */
    public function tanggalBerlakuTerawalUntuk(KelompokPresensi $kelompok, Hari $hari, ?JamPresensi $jamBaru): string
    {
        $sekarang = app(WaktuSekolah::class)->sekarang();
        $hariIni = $sekarang->toDateString();
        $besok = $sekarang->addDay()->toDateString();
        $menit = $sekarang->format('H:i');

        if (Hari::dari($hariIni) !== $hari) {
            return $hariIni;
        }

        $jadwal = $this->untuk($kelompok, $hariIni);

        if ($jadwal->libur !== null || $jadwal->pengecualian !== null) {
            return $hariIni;
        }

        foreach ([$jadwal->jam, $jamBaru] as $jam) {
            if ($jam !== null && $menit >= substr($jam->mulaiMasuk, 0, 5)) {
                return $besok;
            }
        }

        return $hariIni;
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

        $waktu = $this->versiMingguan($kelompok, Hari::dari($tanggal), $tanggal);

        if (! $waktu->hari_sekolah) {
            return new JadwalHarian($tanggal, $kelompok, null);
        }

        return new JadwalHarian($tanggal, $kelompok, new JamPresensi((string) $waktu->mulai_masuk, (string) $waktu->batas_masuk, (string) $waktu->mulai_pulang, (string) $waktu->batas_pulang));
    }

    /**
     * The ids of the weekly versions in force on $tanggal, one per group and
     * day of the week, in one query (as versiMingguan for each).
     *
     * @return list<int>
     */
    public function idVersiBerlaku(string $tanggal): array
    {
        return WaktuPresensi::query()
            ->where(fn (Builder $query): Builder => $query->whereNull('berlaku_mulai')->orWhereDate('berlaku_mulai', '<=', $tanggal))
            ->orderByRaw('berlaku_mulai is null')
            ->orderByDesc('berlaku_mulai')
            ->get(['id', 'kelompok', 'hari', 'berlaku_mulai'])
            ->unique(fn (WaktuPresensi $versi): string => "{$versi->kelompok->value} {$versi->hari->value}")
            ->map(fn (WaktuPresensi $versi): int => (int) $versi->getKey())
            ->values()
            ->all();
    }

    /**
     * The weekly version of a group's day in force on $tanggal: the latest
     * one whose berlaku_mulai is on or before it, or the first version
     * (berlaku_mulai null) when none is.
     */
    public function versiMingguan(KelompokPresensi $kelompok, Hari $hari, string $tanggal): WaktuPresensi
    {
        return WaktuPresensi::query()
            ->where('kelompok', $kelompok->value)
            ->where('hari', $hari->value)
            ->where(fn (Builder $query): Builder => $query->whereNull('berlaku_mulai')->orWhereDate('berlaku_mulai', '<=', $tanggal))
            ->orderByRaw('berlaku_mulai is null')
            ->orderByDesc('berlaku_mulai')
            ->firstOrFail();
    }
}
