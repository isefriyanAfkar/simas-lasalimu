<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\StatusVersiRoster;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Satu-satunya cara membaca roster: pada tanggal X, jam ke-N, siapa
 * mengajar apa kepada siapa. Jurnal kelas, presensi kelas, rekap jam
 * mengajar, dan portal memakai ini; tidak ada modul yang membaca
 * versi_roster atau entri_roster sendiri.
 *
 * Untuk setiap tanggal:
 * 1. jam pelajarannya dari JamPelajaran::antara (hari libur, periode khusus,
 *    lalu jadwal mingguan); tanggal tanpa pelajaran tidak punya jadwal;
 * 2. tanggal di luar rentang semester mana pun tidak punya jadwal;
 * 3. versi yang berlaku adalah versi terbit semester itu yang berlaku_mulai-
 *    nya paling akhir tetapi tidak sesudah tanggal itu; draf tidak pernah
 *    dibaca;
 * 4. entri hari itu yang jam ke-nya tidak ada pada tanggal itu (misalnya
 *    periode khusus dengan jam lebih sedikit) dibaca sebagai tidak ada
 *    jadwal, bukan galat;
 * 5. penugasan yang sudah berakhir sebelum tanggal itu dibaca sebagai
 *    penggantinya kalau penggantinya tepat satu: penugasan semester, rombel,
 *    dan mapel yang sama, berjalan pada tanggal itu, dan tidak dipakai versi
 *    itu (jadi rekan team teaching bukan pengganti). Selain itu pelajarannya
 *    tetap tampil tanpa guru.
 *
 * Peserta yang dihasilkan adalah siswa yang DIHARAPKAN hadir menurut
 * keanggotaan rombel dan kelompok sekarang (keanggotaan tidak bertanggal).
 * Modul yang mencatat kejadian tentang siswa menyimpan siswa_id dan
 * rombel_id saat mencatat, dan tidak menghitung ulang peserta masa lalu dari
 * sini. Jumlah query tetap, berapa pun panjang rentangnya. Hanya membaca,
 * tidak pernah mengunci.
 */
class JadwalPelajaran
{
    public function __construct(
        private JamPelajaran $jamPelajaran,
        private RombelSiswa $rombelSiswa,
        private PenugasanGuru $penugasanGuru,
    ) {}

    /**
     * @return list<KejadianPelajaran>
     */
    public function untuk(string $tanggal): array
    {
        return $this->antara($tanggal, $tanggal);
    }

    /**
     * Semua pelajaran dari $dari sampai $sampai (Y-m-d, keduanya termasuk),
     * urut tanggal, jam ke-, lalu urutan entri.
     *
     * @return list<KejadianPelajaran>
     */
    public function antara(string $dari, string $sampai): array
    {
        return $this->baca($dari, $sampai, null);
    }

    /**
     * Pelajaran yang diajar $ptk: pelajaran rombel dan kelompok, termasuk
     * yang ia terima sebagai guru pengganti.
     *
     * @return list<KejadianPelajaran>
     */
    public function guruAntara(Ptk $ptk, string $dari, string $sampai): array
    {
        return $this->baca($dari, $sampai, fn (KejadianPelajaran $kejadian): bool => $kejadian->ptk?->getKey() === $ptk->getKey());
    }

    /**
     * Pelajaran rombel $rombel sendiri; pelajaran kelompok (lintas rombel)
     * tidak termasuk.
     *
     * @return list<KejadianPelajaran>
     */
    public function rombelAntara(Rombel $rombel, string $dari, string $sampai): array
    {
        return $this->baca($dari, $sampai, fn (KejadianPelajaran $kejadian): bool => $kejadian->rombel?->getKey() === $rombel->getKey());
    }

    /**
     * Pelajaran seorang siswa: pelajaran rombelnya di tahun ajaran semester
     * itu, ditambah pelajaran kelompok yang ia ikuti.
     *
     * @return list<KejadianPelajaran>
     */
    public function siswaAntara(Siswa $siswa, string $dari, string $sampai): array
    {
        $kelompok = array_flip($this->penugasanGuru->idKelompokSiswa($siswa));
        $rombel = [];

        return $this->baca($dari, $sampai, function (KejadianPelajaran $kejadian, Semester $semester) use ($siswa, $kelompok, &$rombel): bool {
            if ($kejadian->kelompok !== null) {
                return isset($kelompok[(int) $kejadian->kelompok->getKey()]);
            }

            $tahunAjaranId = $semester->tahun_ajaran_id;

            if (! array_key_exists($tahunAjaranId, $rombel)) {
                $rombel[$tahunAjaranId] = $this->rombelSiswa->rombelDi($siswa, $tahunAjaranId)?->getKey();
            }

            return $kejadian->rombel !== null && $kejadian->rombel->getKey() === $rombel[$tahunAjaranId];
        });
    }

    /**
     * @param  (Closure(KejadianPelajaran, Semester): bool)|null  $saring
     * @return list<KejadianPelajaran>
     */
    private function baca(string $dari, string $sampai, ?Closure $saring): array
    {
        if ($dari > $sampai) {
            return [];
        }

        $hariPelajaran = $this->jamPelajaran->antara($dari, $sampai);
        $semester = Semester::query()
            ->whereDate('tanggal_mulai', '<=', $sampai)
            ->whereDate('tanggal_selesai', '>=', $dari)
            ->orderBy('tanggal_mulai')
            ->get();

        if ($semester->isEmpty()) {
            return [];
        }

        $versi = $this->versiDipakai($semester, $dari, $sampai);
        $entri = EntriRoster::query()
            ->with([
                'penugasanMengajar.rombel', 'penugasanMengajar.mataPelajaran', 'penugasanMengajar.ptk.user',
                'kelompokMapelPilihan.mataPelajaran', 'kelompokMapelPilihan.ptk.user',
            ])
            ->whereIn('versi_roster_id', $versi->modelKeys())
            ->orderBy('hari')
            ->orderBy('jam_ke')
            ->orderBy('id')
            ->get()
            ->groupBy('versi_roster_id');
        $calonPengganti = $this->calonPengganti($entri->flatten(1), $sampai);
        $versiPerSemester = $versi->groupBy('semester_id');

        $hasil = [];

        foreach ($hariPelajaran as $tanggal => $hari) {
            $semesterTanggal = $semester->first(fn (Semester $satu): bool => $satu->tanggal_mulai->toDateString() <= $tanggal && $satu->tanggal_selesai->toDateString() >= $tanggal);
            $versiTanggal = $semesterTanggal === null ? null : $versiPerSemester->get($semesterTanggal->getKey())
                ?->first(fn (VersiRoster $satu): bool => (string) $satu->berlaku_mulai?->toDateString() <= $tanggal);

            if ($semesterTanggal === null || $versiTanggal === null || ! $hari->adaPelajaran()) {
                continue;
            }

            $slot = [];

            foreach ($hari->slot as $satu) {
                if ($satu->jamKe !== null) {
                    $slot[$satu->jamKe] = $satu;
                }
            }

            $hariKe = Hari::dari($tanggal);
            $entriVersi = $entri->get($versiTanggal->getKey()) ?? new EloquentCollection;
            $dipakaiVersi = array_flip($entriVersi->pluck('penugasan_mengajar_id')->filter()->map(fn (mixed $id): int => (int) $id)->all());

            foreach ($entriVersi as $satu) {
                $jam = $slot[$satu->jam_ke] ?? null;

                if ($satu->hari !== $hariKe || $jam === null) {
                    continue;
                }

                $kelompok = $satu->kelompokMapelPilihan;
                $penugasan = $satu->penugasanMengajar === null ? null : $this->penugasanPada($satu->penugasanMengajar, $tanggal, $dipakaiVersi, $calonPengganti);
                $ptk = $kelompok->ptk ?? ($penugasan === null ? null : $penugasan[1]);
                $berlaku = $penugasan[0] ?? null;
                $mapel = $berlaku->mataPelajaran ?? $kelompok?->mataPelajaran;

                if ($mapel === null) {
                    continue;
                }

                $kejadian = new KejadianPelajaran(
                    $tanggal, $satu->jam_ke, $jam->mulai, $jam->selesai, $jam->mulaiPada, $jam->selesaiPada,
                    $satu, $berlaku, $kelompok, $ptk, $mapel, $berlaku?->rombel,
                );

                if ($saring === null || $saring($kejadian, $semesterTanggal)) {
                    $hasil[] = $kejadian;
                }
            }
        }

        return $hasil;
    }

    /**
     * Versi terbit yang berlaku pada paling sedikit satu tanggal rentang itu,
     * urut berlaku_mulai dari yang paling akhir: per semester, semua yang
     * mulai di dalam rentang ditambah yang berlaku pada $dari.
     *
     * @param  EloquentCollection<int, Semester>  $semester
     * @return EloquentCollection<int, VersiRoster>
     */
    private function versiDipakai(EloquentCollection $semester, string $dari, string $sampai): EloquentCollection
    {
        $semua = VersiRoster::query()
            ->whereIn('semester_id', $semester->modelKeys())
            ->where('status', StatusVersiRoster::Terbit->value)
            ->whereDate('berlaku_mulai', '<=', $sampai)
            ->orderByDesc('berlaku_mulai')
            ->get();

        $dipakai = new EloquentCollection;

        foreach ($semua->groupBy('semester_id') as $daftar) {
            foreach ($daftar as $satu) {
                $dipakai->push($satu);

                if ((string) $satu->berlaku_mulai?->toDateString() <= $dari) {
                    break;
                }
            }
        }

        return $dipakai;
    }

    /**
     * Calon pengganti untuk penugasan yang berakhir sebelum $sampai: semua
     * penugasan dengan semester, rombel, dan mapel yang sama, dalam satu
     * query.
     *
     * @param  Collection<int, EntriRoster>  $entri
     * @return EloquentCollection<int, PenugasanMengajar>
     */
    private function calonPengganti(Collection $entri, string $sampai): EloquentCollection
    {
        $berakhir = $entri->map(fn (EntriRoster $satu): ?PenugasanMengajar => $satu->penugasanMengajar)
            ->filter(fn (?PenugasanMengajar $satu): bool => $satu?->tanggal_selesai !== null && $satu->tanggal_selesai->toDateString() < $sampai);

        if ($berakhir->isEmpty()) {
            return new EloquentCollection;
        }

        return PenugasanMengajar::query()
            ->with(['rombel', 'mataPelajaran', 'ptk.user'])
            ->whereIn('semester_id', $berakhir->pluck('semester_id')->unique()->values()->all())
            ->whereIn('rombel_id', $berakhir->pluck('rombel_id')->unique()->values()->all())
            ->whereIn('mata_pelajaran_id', $berakhir->pluck('mata_pelajaran_id')->unique()->values()->all())
            ->orderBy('id')
            ->get();
    }

    /**
     * Penugasan yang berlaku pada $tanggal untuk sebuah entri, dan gurunya
     * (null kalau tanpa guru).
     *
     * @param  array<int, int>  $dipakaiVersi  id penugasan yang dipakai versi itu (sebagai kunci)
     * @param  EloquentCollection<int, PenugasanMengajar>  $calonPengganti
     * @return array{PenugasanMengajar, Ptk|null}
     */
    private function penugasanPada(PenugasanMengajar $penugasan, string $tanggal, array $dipakaiVersi, EloquentCollection $calonPengganti): array
    {
        if ($penugasan->tanggal_selesai === null || $penugasan->tanggal_selesai->toDateString() >= $tanggal) {
            return [$penugasan, $penugasan->ptk];
        }

        $pengganti = $calonPengganti->filter(fn (PenugasanMengajar $calon): bool => $calon->semester_id === $penugasan->semester_id
            && $calon->rombel_id === $penugasan->rombel_id
            && $calon->mata_pelajaran_id === $penugasan->mata_pelajaran_id
            && ! isset($dipakaiVersi[(int) $calon->getKey()])
            && ($calon->tanggal_selesai === null || $calon->tanggal_selesai->toDateString() >= $tanggal));

        return $pengganti->count() === 1 ? [$pengganti->first(), $pengganti->first()->ptk] : [$penugasan, null];
    }
}
