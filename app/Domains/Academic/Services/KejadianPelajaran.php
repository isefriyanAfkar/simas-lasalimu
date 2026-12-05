<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;

/**
 * Satu pelajaran pada satu tanggal dan jam ke- seperti dibaca
 * JadwalPelajaran: pukulnya (mulai dan selesai "HH:MM" menurut jam sekolah,
 * serta sebagai momen), entri roster asalnya, penugasan yang berlaku pada
 * tanggal itu (bisa penugasan pengganti) atau kelompoknya, guru (null kalau
 * tanpa guru), mapel, dan pesertanya: rombel untuk pelajaran rombel,
 * kelompok untuk pelajaran kelompok. Daftar siswanya dibaca pemakai lewat
 * RombelSiswa atau PenugasanGuru, dan itu adalah siswa yang diharapkan
 * hadir, bukan catatan kehadiran.
 */
final readonly class KejadianPelajaran
{
    public function __construct(
        public string $tanggal,
        public int $jamKe,
        public string $mulai,
        public string $selesai,
        public CarbonImmutable $mulaiPada,
        public CarbonImmutable $selesaiPada,
        public EntriRoster $entri,
        public ?PenugasanMengajar $penugasan,
        public ?KelompokMapelPilihan $kelompok,
        public ?Ptk $ptk,
        public MataPelajaran $mataPelajaran,
        public ?Rombel $rombel,
    ) {}
}
