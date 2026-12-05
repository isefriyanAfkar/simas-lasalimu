<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\SumberJamPelajaran;
use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\WaktuSekolah;
use Carbon\CarbonImmutable;

/**
 * The one way to read which lessons take place on a date and at what time.
 * In this order:
 * 1. a holiday of any kind (HariLiburPelajaran): no lessons;
 * 2. a special period covering that date (periode_khusus, both ends
 *    included): the pattern its day of the week has in the period, or no
 *    lessons when it has none. Periods never overlap
 *    (PeriodeKhususService); after one ends the weekly schedule holds
 *    again by itself;
 * 3. the weekly schedule (pola_jam_mingguan): the version of that day of
 *    the week in force on that date, the latest whose berlaku_mulai is on
 *    or before it; its pattern's slots, or no lessons when the version has
 *    no pattern. A past date keeps the version that held on it;
 * 4. no version on or before that date: no lessons.
 * The lesson number (jam ke-) is counted from the slots of kind pelajaran
 * (PolaJam::slotBernomor); times are on the school's clock (WaktuSekolah).
 * Other modules never read pola_jam, slot_pola_jam, pola_jam_mingguan,
 * periode_khusus or hari_periode_khusus themselves. Reads only; never
 * locks.
 */
class JamPelajaran
{
    public const string PESAN_HARI_INI = 'Jam pelajaran hari ini sudah dimulai menurut jadwal lama atau jadwal baru, jadi perubahan ini tidak boleh mengenai hari ini.';

    public function __construct(private HariLiburPelajaran $hariLibur, private WaktuSekolah $waktuSekolah) {}

    /**
     * @param  string  $tanggal  Y-m-d, a date on the school's clock
     */
    public function untuk(string $tanggal): HariPelajaran
    {
        $libur = $this->hariLibur->liburPada($tanggal);

        if ($libur !== null) {
            return new HariPelajaran($tanggal, SumberJamPelajaran::Libur, $libur, []);
        }

        $periode = PeriodeKhusus::query()
            ->whereDate('tanggal_mulai', '<=', $tanggal)
            ->whereDate('tanggal_selesai', '>=', $tanggal)
            ->first();

        if ($periode !== null) {
            $polaPeriode = HariPeriodeKhusus::query()
                ->with('polaJam.slot')
                ->where('periode_khusus_id', $periode->getKey())
                ->where('hari', Hari::dari($tanggal)->value)
                ->first()
                ?->polaJam;

            return new HariPelajaran($tanggal, SumberJamPelajaran::PeriodeKhusus, $periode->nama, $polaPeriode === null ? [] : $this->slot($tanggal, $polaPeriode));
        }

        $versi = $this->versiMingguan(Hari::dari($tanggal), $tanggal);

        if ($versi?->polaJam === null) {
            return new HariPelajaran($tanggal, SumberJamPelajaran::TanpaPola, null, []);
        }

        return new HariPelajaran($tanggal, SumberJamPelajaran::Mingguan, $versi->polaJam->nama, $this->slot($tanggal, $versi->polaJam));
    }

    public function hariIni(): HariPelajaran
    {
        return $this->untuk($this->waktuSekolah->hariIni());
    }

    /**
     * Today as it would be if its source were $polaJam (null: no lessons),
     * named $nama: what a change of the schedule would make of today. A
     * holiday still comes first.
     */
    public function hariIniDengan(?PolaJam $polaJam, SumberJamPelajaran $sumber, ?string $nama): HariPelajaran
    {
        $hariIni = $this->waktuSekolah->hariIni();
        $libur = $this->hariLibur->liburPada($hariIni);

        if ($libur !== null) {
            return new HariPelajaran($hariIni, SumberJamPelajaran::Libur, $libur, []);
        }

        if ($polaJam === null) {
            return new HariPelajaran($hariIni, SumberJamPelajaran::TanpaPola, null, []);
        }

        return new HariPelajaran($hariIni, $sumber, $nama, $this->slot($hariIni, $polaJam->loadMissing('slot')));
    }

    /**
     * Today by the weekly schedule alone (a holiday still first), as if no
     * special period covered it: what today becomes when a period leaves it.
     */
    public function hariIniMenurutMingguan(): HariPelajaran
    {
        $hariIni = $this->waktuSekolah->hariIni();
        $polaJam = $this->versiMingguan(Hari::dari($hariIni), $hariIni)?->polaJam;

        return $this->hariIniDengan($polaJam, SumberJamPelajaran::Mingguan, $polaJam?->nama);
    }

    /**
     * The one check every change of the schedule makes for today: today's
     * lessons may change from what they are now to $baru only while neither
     * today's first slot now nor the first slot of $baru has started. A
     * change that leaves today's slots as they are is always allowed. Used
     * by PolaJamMingguanService and PeriodeKhususService, so a change never
     * rewrites a day already under way, by the old schedule or the new one.
     */
    public function hariIniBolehBerubahMenjadi(HariPelajaran $baru): bool
    {
        $lama = $this->hariIni();

        if (self::sidikSlot($lama) === self::sidikSlot($baru)) {
            return true;
        }

        $sekarang = $this->waktuSekolah->sekarang();

        foreach ([$lama, $baru] as $hari) {
            $pertama = $hari->slot[0] ?? null;

            if ($pertama !== null && $sekarang->gte($pertama->mulaiPada)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function sidikSlot(HariPelajaran $hari): array
    {
        return array_map(fn (SlotJamPelajaran $slot): string => "{$slot->mulai}-{$slot->selesai}-{$slot->jenis->value}", $hari->slot);
    }

    /**
     * The earliest date a change of unknown content may take effect (Y-m-d):
     * today while today's first slot has not started (or today has no
     * slots), else tomorrow. The same rule as tanggalBerlakuTerawalUntuk,
     * for a change that would leave today without lessons; it decides when
     * a version or a period has started.
     */
    public function tanggalBerlakuTerawal(): string
    {
        return $this->tanggalBerlakuTerawalUntuk($this->hariIniDengan(null, SumberJamPelajaran::TanpaPola, null));
    }

    /**
     * The earliest date a change may take effect when it would make today
     * $hariIniBaru: today only when hariIniBolehBerubahMenjadi allows it
     * (neither today's first slot now nor the new one has started, or the
     * slots stay as they are), else tomorrow. The one rule for every
     * earliest date of the lesson schedule: the services and the forms ask
     * here with what today would become.
     */
    public function tanggalBerlakuTerawalUntuk(HariPelajaran $hariIniBaru): string
    {
        $sekarang = $this->waktuSekolah->sekarang();

        return $this->hariIniBolehBerubahMenjadi($hariIniBaru)
            ? $sekarang->toDateString()
            : $sekarang->addDay()->toDateString();
    }

    /**
     * The weekly version of a day of the week in force on $tanggal: the
     * latest one whose berlaku_mulai is on or before it, or null when none
     * is.
     */
    public function versiMingguan(Hari $hari, string $tanggal): ?PolaJamMingguan
    {
        return PolaJamMingguan::query()
            ->with('polaJam.slot')
            ->where('hari', $hari->value)
            ->whereDate('berlaku_mulai', '<=', $tanggal)
            ->orderByDesc('berlaku_mulai')
            ->first();
    }

    /**
     * The ids of the weekly versions in force on $tanggal, one per day of
     * the week that has one, in one query (as versiMingguan for each).
     *
     * @return list<int>
     */
    public function idVersiBerlaku(string $tanggal): array
    {
        return PolaJamMingguan::query()
            ->whereDate('berlaku_mulai', '<=', $tanggal)
            ->orderByDesc('berlaku_mulai')
            ->get(['id', 'hari', 'berlaku_mulai'])
            ->unique(fn (PolaJamMingguan $versi): int => $versi->hari->value)
            ->map(fn (PolaJamMingguan $versi): int => (int) $versi->getKey())
            ->values()
            ->all();
    }

    /**
     * The number of lessons the weekly schedule alone gives each date from
     * $mulai to $selesai (Y-m-d => count), ignoring holidays and special
     * periods: what a day "usually" has. Two queries, whatever the range.
     *
     * @return array<string, int>
     */
    public function jumlahPelajaranMingguan(string $mulai, string $selesai): array
    {
        $versi = PolaJamMingguan::query()
            ->with('polaJam.slot')
            ->whereDate('berlaku_mulai', '<=', $selesai)
            ->orderByDesc('berlaku_mulai')
            ->get()
            ->groupBy(fn (PolaJamMingguan $satu): int => $satu->hari->value);

        $hasil = [];

        for ($tanggal = CarbonImmutable::parse($mulai); $tanggal->toDateString() <= $selesai; $tanggal = $tanggal->addDay()) {
            $berlaku = $versi->get($tanggal->dayOfWeekIso)?->first(fn (PolaJamMingguan $satu): bool => $satu->berlaku_mulai->toDateString() <= $tanggal->toDateString());
            $hasil[$tanggal->toDateString()] = $berlaku?->polaJam === null ? 0 : self::jumlahPelajaran($berlaku->polaJam);
        }

        return $hasil;
    }

    public static function jumlahPelajaran(PolaJam $polaJam): int
    {
        return count(array_filter($polaJam->slotBernomor(), fn (array $slot): bool => $slot['jamKe'] !== null));
    }

    /**
     * @return list<SlotJamPelajaran>
     */
    private function slot(string $tanggal, PolaJam $polaJam): array
    {
        return array_map(fn (array $slot): SlotJamPelajaran => new SlotJamPelajaran(
            $slot['jamKe'],
            $slot['mulai'],
            $slot['selesai'],
            $slot['jenis'],
            $this->waktuSekolah->pada($tanggal, $slot['mulai']),
            $this->waktuSekolah->pada($tanggal, $slot['selesai']),
        ), $polaJam->slotBernomor());
    }
}
