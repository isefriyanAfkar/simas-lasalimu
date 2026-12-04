<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\SumberJamPelajaran;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\WaktuSekolah;

/**
 * The one way to read which lessons take place on a date and at what time.
 * In this order:
 * 1. a holiday of any kind (HariLiburPelajaran): no lessons;
 * 2. the weekly schedule (pola_jam_mingguan): the version of that day of
 *    the week in force on that date, the latest whose berlaku_mulai is on
 *    or before it; its pattern's slots, or no lessons when the version has
 *    no pattern. A past date keeps the version that held on it;
 * 3. no version on or before that date: no lessons.
 * The lesson number (jam ke-) is counted from the slots of kind pelajaran
 * (PolaJam::slotBernomor); times are on the school's clock (WaktuSekolah).
 * Other modules never read pola_jam, slot_pola_jam or pola_jam_mingguan
 * themselves. Reads only; never locks.
 */
class JamPelajaran
{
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
     * The earliest date a change of the schedule may take effect (Y-m-d):
     * today while today's first slot has not started (or today has no
     * slots), else tomorrow. A change never rewrites a day already under
     * way.
     */
    public function tanggalBerlakuTerawal(): string
    {
        $sekarang = $this->waktuSekolah->sekarang();
        $pertama = $this->untuk($sekarang->toDateString())->slot[0] ?? null;

        return $pertama === null || $sekarang->lt($pertama->mulaiPada)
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
