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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Satu-satunya cara membaca pelajaran apa yang berlangsung pada suatu
 * tanggal dan pukul berapa. Urutannya:
 * 1. hari libur jenis apa pun (HariLiburPelajaran): tidak ada pelajaran;
 * 2. periode khusus yang mencakup tanggal itu (periode_khusus, kedua
 *    ujungnya termasuk): pola milik hari itu di dalam periode, atau tidak
 *    ada pelajaran kalau hari itu tanpa pola. Periode tidak pernah
 *    bertumpuk (PeriodeKhususService); sesudah periode berakhir, jadwal
 *    mingguan berlaku lagi dengan sendirinya;
 * 3. jadwal mingguan (pola_jam_mingguan): versi hari itu yang berlaku pada
 *    tanggal tersebut, yaitu yang berlaku_mulai-nya paling akhir tetapi
 *    tidak sesudah tanggal itu; slot polanya, atau tidak ada pelajaran
 *    kalau versinya tanpa pola. Tanggal lampau tetap memakai versi yang
 *    berlaku saat itu;
 * 4. tidak ada versi pada atau sebelum tanggal itu: tidak ada pelajaran.
 * Satu tanggal dibaca lewat untuk, satu rentang lewat antara; keduanya
 * memakai aturan yang sama. Jam ke- dihitung dari slot berjenis pelajaran
 * (PolaJam::slotBernomor); pukulnya menurut jam sekolah (WaktuSekolah).
 * Modul lain tidak pernah membaca pola_jam, slot_pola_jam,
 * pola_jam_mingguan, periode_khusus, atau hari_periode_khusus sendiri.
 * Hanya membaca, tidak pernah mengunci.
 */
class JamPelajaran
{
    public const string PESAN_HARI_INI = 'Jam pelajaran hari ini sudah dimulai menurut jadwal lama atau jadwal baru, jadi perubahan ini tidak boleh mengenai hari ini.';

    public function __construct(private HariLiburPelajaran $hariLibur, private WaktuSekolah $waktuSekolah) {}

    /**
     * Jam pelajaran satu tanggal (Y-m-d, menurut jam sekolah).
     */
    public function untuk(string $tanggal): HariPelajaran
    {
        return $this->antara($tanggal, $tanggal)[$tanggal];
    }

    /**
     * Jam pelajaran setiap tanggal dari $dari sampai $sampai (Y-m-d, keduanya
     * termasuk), dengan urutan yang sama seperti untuk. Jumlah query tetap,
     * berapa pun panjang rentangnya: hari libur, periode khusus beserta pola
     * harinya, dan versi mingguan beserta polanya masing-masing dimuat
     * sekali. Kosong kalau $dari sesudah $sampai.
     *
     * @return array<string, HariPelajaran> tanggal Y-m-d => hari, urut tanggal
     */
    public function antara(string $dari, string $sampai): array
    {
        if ($dari > $sampai) {
            return [];
        }

        $libur = $this->hariLibur->liburAntara($dari, $sampai);

        $periode = PeriodeKhusus::query()
            ->with('hari.polaJam.slot')
            ->whereDate('tanggal_mulai', '<=', $sampai)
            ->whereDate('tanggal_selesai', '>=', $dari)
            ->get();

        $versiPerHari = $this->versiMingguanSampai($sampai);

        $hasil = [];

        for ($hari = CarbonImmutable::parse($dari); $hari->toDateString() <= $sampai; $hari = $hari->addDay()) {
            $tanggal = $hari->toDateString();
            $hasil[$tanggal] = $this->hariPelajaran(
                $tanggal,
                $libur[$tanggal] ?? null,
                $periode->first(fn (PeriodeKhusus $satu): bool => $satu->tanggal_mulai->toDateString() <= $tanggal && $satu->tanggal_selesai->toDateString() >= $tanggal),
                self::versiBerlakuDari($versiPerHari, $tanggal),
            );
        }

        return $hasil;
    }

    /**
     * Tanggal dari $dari sampai $sampai yang jam pelajarannya tidak diambil
     * dari jadwal mingguan, dengan urutan yang sama seperti untuk: hari libur
     * dan tanggal di dalam periode khusus. Dua query, tanpa pola dan slot,
     * untuk pemeriksaan yang hanya perlu tahu apakah jadwal mingguan berlaku.
     *
     * @return array<string, true> tanggal Y-m-d => true
     */
    public function tanggalBukanMingguan(string $dari, string $sampai): array
    {
        if ($dari > $sampai) {
            return [];
        }

        $hasil = array_map(fn (): bool => true, $this->hariLibur->liburAntara($dari, $sampai));

        $periode = PeriodeKhusus::query()
            ->whereDate('tanggal_mulai', '<=', $sampai)
            ->whereDate('tanggal_selesai', '>=', $dari)
            ->get(['id', 'tanggal_mulai', 'tanggal_selesai']);

        foreach ($periode as $satu) {
            $selesai = min($satu->tanggal_selesai->toDateString(), $sampai);

            for ($hari = CarbonImmutable::parse(max($satu->tanggal_mulai->toDateString(), $dari)); $hari->toDateString() <= $selesai; $hari = $hari->addDay()) {
                $hasil[$hari->toDateString()] = true;
            }
        }

        return $hasil;
    }

    /**
     * Jam pelajaran mingguan selama tujuh hari mulai $tanggal: untuk setiap
     * hari, slot pola versi mingguan yang berlaku pada tanggal itu,
     * termasuk upacara, apel, dan istirahat. Hari libur dan periode khusus
     * diabaikan, karena roster pelajaran bersifat mingguan. Hari tanpa pola
     * tidak dimuat. Untuk kisi dan cetak roster.
     *
     * @return array<int, HariPelajaran> nilai Hari (1..7) => hari, urut Senin sampai Minggu
     */
    public function mingguanPada(string $tanggal): array
    {
        $awal = CarbonImmutable::parse($tanggal);
        $versiPerHari = $this->versiMingguanSampai($awal->addDays(6)->toDateString());
        $hasil = [];

        for ($geser = 0; $geser < 7; $geser++) {
            $tanggalHari = $awal->addDays($geser)->toDateString();
            $pola = self::versiBerlakuDari($versiPerHari, $tanggalHari)?->polaJam;

            if ($pola !== null) {
                $hasil[Hari::dari($tanggalHari)->value] = new HariPelajaran($tanggalHari, SumberJamPelajaran::Mingguan, $pola->nama, $this->slot($tanggalHari, $pola));
            }
        }

        ksort($hasil);

        return $hasil;
    }

    private function hariPelajaran(string $tanggal, ?string $libur, ?PeriodeKhusus $periode, ?PolaJamMingguan $versi): HariPelajaran
    {
        if ($libur !== null) {
            return new HariPelajaran($tanggal, SumberJamPelajaran::Libur, $libur, []);
        }

        if ($periode !== null) {
            $polaPeriode = $periode->hari
                ->first(fn (HariPeriodeKhusus $hari): bool => $hari->hari === Hari::dari($tanggal))
                ?->polaJam;

            return new HariPelajaran($tanggal, SumberJamPelajaran::PeriodeKhusus, $periode->nama, $polaPeriode === null ? [] : $this->slot($tanggal, $polaPeriode));
        }

        if ($versi?->polaJam === null) {
            return new HariPelajaran($tanggal, SumberJamPelajaran::TanpaPola, null, []);
        }

        return new HariPelajaran($tanggal, SumberJamPelajaran::Mingguan, $versi->polaJam->nama, $this->slot($tanggal, $versi->polaJam));
    }

    /**
     * Semua versi mingguan yang mulai paling lambat $sampai, beserta polanya,
     * dikelompokkan per hari (1..7) dan diurutkan dari yang paling akhir.
     *
     * @return Collection<int|string, EloquentCollection<int, PolaJamMingguan>>
     */
    private function versiMingguanSampai(string $sampai): Collection
    {
        return PolaJamMingguan::query()
            ->with('polaJam.slot')
            ->whereDate('berlaku_mulai', '<=', $sampai)
            ->orderByDesc('berlaku_mulai')
            ->get()
            ->groupBy(fn (PolaJamMingguan $satu): int => $satu->hari->value)
            ->toBase();
    }

    /**
     * Versi yang berlaku pada $tanggal dari hasil versiMingguanSampai: yang
     * paling akhir tetapi tidak sesudah $tanggal.
     *
     * @param  Collection<int|string, EloquentCollection<int, PolaJamMingguan>>  $versiPerHari
     */
    private static function versiBerlakuDari(Collection $versiPerHari, string $tanggal): ?PolaJamMingguan
    {
        return $versiPerHari->get(Hari::dari($tanggal)->value)
            ?->first(fn (PolaJamMingguan $satu): bool => $satu->berlaku_mulai->toDateString() <= $tanggal);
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
     * Jumlah jam pelajaran yang diberikan jadwal mingguan saja pada setiap
     * tanggal dari $mulai sampai $selesai (Y-m-d => jumlah), tanpa melihat
     * hari libur dan periode khusus: jumlah jam yang "biasanya" dimiliki hari
     * itu. Jumlah query tetap, berapa pun panjang rentangnya.
     *
     * @return array<string, int>
     */
    public function jumlahPelajaranMingguan(string $mulai, string $selesai): array
    {
        $versiPerHari = $this->versiMingguanSampai($selesai);

        $hasil = [];

        for ($hari = CarbonImmutable::parse($mulai); $hari->toDateString() <= $selesai; $hari = $hari->addDay()) {
            $berlaku = self::versiBerlakuDari($versiPerHari, $hari->toDateString());
            $hasil[$hari->toDateString()] = $berlaku?->polaJam === null ? 0 : self::jumlahPelajaran($berlaku->polaJam);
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
