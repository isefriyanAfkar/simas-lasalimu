<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\JenisSemester;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Services\WaktuSekolah;
use Carbon\CarbonImmutable;

/**
 * The one standard way to read the active school year and semester. Every
 * module must use this instead of querying status_aktif itself.
 */
class PeriodeAkademik
{
    public function tahunAjaranAktif(): ?TahunAjaran
    {
        return TahunAjaran::query()->where('status_aktif', true)->first();
    }

    /**
     * Tahun ajaran yang rentangnya memuat $tanggal (Y-m-d, kedua ujung
     * termasuk), aktif atau tidak, atau null. Rentang dua tahun ajaran tidak
     * pernah beririsan (TahunAjaranService), jadi paling banyak satu.
     */
    public function tahunAjaranPada(string $tanggal): ?TahunAjaran
    {
        return TahunAjaran::query()
            ->whereDate('tanggal_mulai', '<=', $tanggal)
            ->whereDate('tanggal_selesai', '>=', $tanggal)
            ->first();
    }

    /**
     * Semester yang rentangnya memuat $tanggal (Y-m-d, kedua ujung termasuk),
     * aktif atau tidak, atau null kalau tanggal itu di luar semester mana
     * pun. Dipakai untuk kejadian masa lalu yang harus dicatat pada
     * semesternya sendiri, bukan semester aktif sekarang.
     */
    public function semesterPada(string $tanggal): ?Semester
    {
        return Semester::query()
            ->whereDate('tanggal_mulai', '<=', $tanggal)
            ->whereDate('tanggal_selesai', '>=', $tanggal)
            ->orderBy('tanggal_mulai')
            ->first();
    }

    public function semesterAktif(): ?Semester
    {
        return Semester::query()->with('tahunAjaran')->where('status_aktif', true)->first();
    }

    /**
     * Semester aktif yang berakhir dalam $batasHari hari atau kurang dari
     * hari ini (termasuk yang sudah lewat tetapi masih aktif) dan belum punya
     * semester sesudahnya (semester lain yang tanggal_mulai-nya lebih besar
     * dari tanggal_selesai-nya), atau null. Dipakai peringatan dasbor
     * supaya operator menambah semester berikutnya sebelum presensi gerbang
     * berhenti.
     */
    public function semesterAktifSegeraBerakhir(int $batasHari = 14): ?Semester
    {
        $semester = $this->semesterAktif();

        if ($semester === null) {
            return null;
        }

        $selesai = $semester->tanggal_selesai->toDateString();
        $batas = CarbonImmutable::parse(app(WaktuSekolah::class)->hariIni())->addDays($batasHari)->toDateString();

        if ($selesai > $batas) {
            return null;
        }

        $adaSesudahnya = Semester::query()->whereDate('tanggal_mulai', '>', $selesai)->exists();

        return $adaSesudahnya ? null : $semester;
    }

    /**
     * Tanggal terakhir (Y-m-d) semester Genap tahun ajaran aktif, atau null
     * kalau tidak ada tahun ajaran aktif atau semester Genap-nya.
     */
    public function akhirSemesterGenapTahunAjaranAktif(): ?string
    {
        $tahunAjaran = $this->tahunAjaranAktif();

        if ($tahunAjaran === null) {
            return null;
        }

        return Semester::query()
            ->where('tahun_ajaran_id', $tahunAjaran->getKey())
            ->where('jenis', JenisSemester::Genap->value)
            ->first()
            ?->tanggal_selesai->toDateString();
    }

    /**
     * @throws PelanggaranAturanAkademik
     */
    public function tahunAjaranAktifAtauGagal(): TahunAjaran
    {
        return $this->tahunAjaranAktif() ?? throw PelanggaranAturanAkademik::belumAdaTahunAjaranAktif();
    }

    /**
     * @throws PelanggaranAturanAkademik
     */
    public function semesterAktifAtauGagal(): Semester
    {
        return $this->semesterAktif() ?? throw PelanggaranAturanAkademik::belumAdaSemesterAktif();
    }
}
