<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\WaktuSekolah;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu-satunya cara membaca jam presensi yang berlaku bagi sebuah kelompok
 * pada suatu tanggal. Urutannya:
 * 1. hari libur untuk semua atau untuk kelompok itu (HariLibur, kedua ujung
 *    rentang termasuk): tidak ada presensi hari itu;
 * 2. pengecualian waktu pada tanggal dan kelompok itu
 *    (PengecualianWaktuPresensi): jamnya berlaku, juga pada hari yang
 *    menurut jadwal mingguan bukan hari sekolah dan juga di luar semester;
 * 3. semester: tanggal yang tidak masuk rentang semester mana pun
 *    (PeriodeAkademik::semesterPada), misalnya jeda antarsemester, bukan
 *    hari sekolah;
 * 4. jadwal mingguan kelompok itu untuk hari dalam pekan (WaktuPresensi)
 *    pada versi yang berlaku di tanggal itu (versiMingguan), kalau hari itu
 *    hari sekolah. Jadi tanggal lampau tetap memakai jam mingguan yang
 *    berlaku saat itu.
 * Hanya membaca; tidak pernah mengunci.
 */
class JadwalPresensi
{
    public const string VERSI_BERLAKU = 'Berlaku';

    public const string VERSI_TERJADWAL = 'Terjadwal';

    public const string VERSI_SUDAH_LEWAT = 'Sudah lewat';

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
     * Apakah $tanggal (Y-m-d) hari kerja tanpa semester: tidak masuk
     * rentang semester mana pun, tetapi bagi salah satu kelompok sebenarnya
     * hari sekolah (jadwal mingguan, bukan libur) sehingga presensi gerbang
     * ditolak. Pengecualian waktu di tanggal itu membuatnya tetap hari
     * sekolah, jadi bukan hari kerja tanpa semester.
     */
    public function hariKerjaTanpaSemester(string $tanggal): bool
    {
        if (app(PeriodeAkademik::class)->semesterPada($tanggal) !== null) {
            return false;
        }

        foreach (KelompokPresensi::cases() as $kelompok) {
            $jadwal = $this->susun($kelompok, $tanggal);

            if ($jadwal->hariSekolah() && $jadwal->pengecualian === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Jadwal sebuah kelompok pada $tanggal (Y-m-d, tanggal di jam sekolah),
     * dengan urutan yang dijelaskan di docblock kelas.
     */
    public function untuk(KelompokPresensi $kelompok, string $tanggal): JadwalHarian
    {
        $jadwal = $this->susun($kelompok, $tanggal);

        if ($jadwal->hariSekolah() && $jadwal->pengecualian === null && app(PeriodeAkademik::class)->semesterPada($tanggal) === null) {
            return new JadwalHarian($tanggal, $kelompok, null);
        }

        return $jadwal;
    }

    /**
     * Jadwal menurut libur, pengecualian waktu, dan jadwal mingguan saja,
     * tanpa aturan semester.
     */
    private function susun(KelompokPresensi $kelompok, string $tanggal): JadwalHarian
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
     * Apakah presensi gerbang sebuah jadwal harian (dari untuk) sudah
     * selesai: tanggal lampau sudah selesai, tanggal mendatang belum. Hari
     * ini selesai kalau bukan hari sekolah, atau menit Batas pulang sudah
     * lewat (pukul 17.00 masih menerima scan sampai 17.00.59). Satu aturan
     * untuk scan yang ditolak (PresensiGerbangService::pindai) dan hari yang
     * ditutup (PenutupanPresensiService::jalankan).
     */
    public function sudahSelesai(JadwalHarian $jadwal): bool
    {
        $sekarang = app(WaktuSekolah::class)->sekarang();
        $hariIni = $sekarang->toDateString();

        if ($jadwal->tanggal !== $hariIni) {
            return $jadwal->tanggal < $hariIni;
        }

        return $jadwal->jam === null || $sekarang->format('H:i') > substr($jadwal->jam->batasPulang, 0, 5);
    }

    /**
     * Status sebuah versi mingguan hari ini: Terjadwal kalau tanggalnya
     * sesudah hari ini, Berlaku kalau versi itu yang berlaku hari ini
     * ($idBerlakuHariIni, dari idVersiBerlaku hari ini, dibaca sekali oleh
     * pemanggil), selain itu Sudah lewat.
     *
     * @param  list<int>  $idBerlakuHariIni
     */
    public function statusVersi(WaktuPresensi $versi, array $idBerlakuHariIni): string
    {
        if ($versi->berlaku_mulai !== null && $versi->berlaku_mulai->toDateString() > app(WaktuSekolah::class)->hariIni()) {
            return self::VERSI_TERJADWAL;
        }

        return in_array((int) $versi->getKey(), $idBerlakuHariIni, true) ? self::VERSI_BERLAKU : self::VERSI_SUDAH_LEWAT;
    }

    /**
     * Apakah sebuah versi mingguan masih boleh dibatalkan: versi yang
     * tanggalnya sesudah hari ini selalu boleh. Versi bertanggal hari ini
     * boleh selama hari ini masih boleh dijadikan tanggal mulai versi lain
     * dengan jam versi sebelumnya (tanggalBerlakuTerawalUntuk), yaitu
     * sebelum presensi kelompok itu hari ini dibuka dan sebelum jam Mulai
     * masuk versi sebelumnya; membatalkan sama dengan kembali ke jam itu.
     * Versi pertama dan versi bertanggal sebelum hari ini tidak boleh.
     */
    public function bolehDibatalkan(WaktuPresensi $versi): bool
    {
        $sekarang = app(WaktuSekolah::class)->sekarang();
        $hariIni = $sekarang->toDateString();
        $tanggal = $versi->berlaku_mulai?->toDateString();

        if ($tanggal === null || $tanggal < $hariIni) {
            return false;
        }

        if ($tanggal > $hariIni) {
            return true;
        }

        $sebelumnya = $this->versiMingguan($versi->kelompok, $versi->hari, $sekarang->subDay()->toDateString());
        $jamSebelumnya = $sebelumnya->hari_sekolah
            ? new JamPresensi((string) $sebelumnya->mulai_masuk, (string) $sebelumnya->batas_masuk, (string) $sebelumnya->mulai_pulang, (string) $sebelumnya->batas_pulang)
            : null;

        return $this->tanggalBerlakuTerawalUntuk($versi->kelompok, $versi->hari, $jamSebelumnya) === $hariIni;
    }

    /**
     * Tanggal bawaan form Ubah sebuah versi mingguan: tanggal versi itu
     * sendiri kalau Terjadwal (simpan mengubah versi itu), selain itu
     * tanggal pertama yang jatuh pada hari versi itu, mulai dari
     * tanggalBerlakuTerawalUntuk kelompok dan hari itu.
     */
    public function tanggalBawaanUbah(WaktuPresensi $versi): string
    {
        $tanggal = $versi->berlaku_mulai?->toDateString();

        if ($tanggal !== null && $tanggal > app(WaktuSekolah::class)->hariIni()) {
            return $tanggal;
        }

        $hari = CarbonImmutable::parse($this->tanggalBerlakuTerawalUntuk($versi->kelompok, $versi->hari, null));

        while (Hari::dari($hari->toDateString()) !== $versi->hari) {
            $hari = $hari->addDay();
        }

        return $hari->toDateString();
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

    /**
     * Versi mingguan sebuah kelompok yang berlaku pada setiap tanggal dari
     * $dari sampai $sampai, dengan aturan yang sama seperti versiMingguan,
     * tetapi dibaca dalam satu query. Tanggal yang harinya tidak punya versi
     * sama sekali tidak dimasukkan.
     *
     * @return array<string, WaktuPresensi> kunci: tanggal Y-m-d
     */
    public function versiMingguanAntara(KelompokPresensi $kelompok, string $dari, string $sampai): array
    {
        $semua = WaktuPresensi::query()
            ->where('kelompok', $kelompok->value)
            ->where(fn (Builder $query): Builder => $query->whereNull('berlaku_mulai')->orWhereDate('berlaku_mulai', '<=', $sampai))
            ->orderByRaw('berlaku_mulai is null')
            ->orderByDesc('berlaku_mulai')
            ->get()
            ->groupBy(fn (WaktuPresensi $versi): int => $versi->hari->value);

        $hasil = [];

        for ($tanggal = CarbonImmutable::parse($dari); $tanggal->toDateString() <= $sampai; $tanggal = $tanggal->addDay()) {
            $tanggalString = $tanggal->toDateString();
            $versi = $semua->get(Hari::dari($tanggalString)->value)?->first(
                fn (WaktuPresensi $satu): bool => $satu->berlaku_mulai === null || $satu->berlaku_mulai->toDateString() <= $tanggalString,
            );

            if ($versi !== null) {
                $hasil[$tanggalString] = $versi;
            }
        }

        return $hasil;
    }
}
