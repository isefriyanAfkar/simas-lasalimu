<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;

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
