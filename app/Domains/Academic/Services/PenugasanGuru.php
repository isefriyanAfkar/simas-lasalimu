<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Semester;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The one standard way to read what a teacher teaches: the running
 * assignments (rombel and subject) and the groups of a subject of kind
 * pilihan in the active semester, the members of a group, and the teaching
 * load per semester. Class journals, attendance and every other module use
 * this instead of querying penugasan_mengajar, kelompok_mapel_pilihan or
 * anggota_kelompok_mapel_pilihan themselves. The active semester comes from
 * PeriodeAkademik. Plain reads, no locks.
 */
class PenugasanGuru
{
    /**
     * A certified teacher (sertifikasi) is flagged below this many JP per
     * week.
     */
    public const int BATAS_JP_SERTIFIKASI = 24;

    public function __construct(private PeriodeAkademik $periodeAkademik, private WaktuSekolah $waktuSekolah) {}

    /**
     * The teacher's running assignments in the active semester (not ended,
     * or ending today or later), with rombel and subject loaded, by rombel
     * then subject in display order. Empty without an active semester.
     *
     * @return EloquentCollection<int, PenugasanMengajar>
     */
    public function penugasanSemesterAktif(Ptk $ptk): EloquentCollection
    {
        $semester = $this->periodeAkademik->semesterAktif();

        if ($semester === null) {
            return new EloquentCollection;
        }

        return PenugasanMengajar::query()
            ->with(['rombel', 'mataPelajaran'])
            ->where('penugasan_mengajar.semester_id', $semester->getKey())
            ->where('penugasan_mengajar.ptk_id', $ptk->getKey())
            ->berjalan()
            ->join('rombel', 'rombel.id', '=', 'penugasan_mengajar.rombel_id')
            ->join('mata_pelajaran', 'mata_pelajaran.id', '=', 'penugasan_mengajar.mata_pelajaran_id')
            ->orderBy('rombel.tingkat')
            ->orderByRaw('CHAR_LENGTH(rombel.penanda)')
            ->orderBy('rombel.penanda')
            ->orderByRaw('mata_pelajaran.urutan is null')
            ->orderBy('mata_pelajaran.urutan')
            ->orderBy('mata_pelajaran.nama')
            ->select('penugasan_mengajar.*')
            ->get();
    }

    /**
     * Apakah PTK itu guru BK: punya penugasan berjalan di semester aktif
     * dengan mata pelajaran berlayanan BK (LayananMapel::Bk). Satu-satunya
     * sumber "siapa guru BK". False tanpa semester aktif.
     */
    public function adalahGuruBk(Ptk $ptk): bool
    {
        return $this->penugasanSemesterAktif($ptk)->contains(
            fn (PenugasanMengajar $penugasan): bool => $penugasan->mataPelajaran->layanan === LayananMapel::Bk,
        );
    }

    /**
     * Semua guru BK di semester aktif (lihat adalahGuruBk), tanpa
     * duplikat, urut nama. Kosong tanpa semester aktif.
     *
     * @return EloquentCollection<int, Ptk>
     */
    public function guruBkSemesterAktif(): EloquentCollection
    {
        $semester = $this->periodeAkademik->semesterAktif();

        if ($semester === null) {
            return new EloquentCollection;
        }

        return Ptk::query()
            ->with('user')
            ->whereExists(PenugasanMengajar::query()
                ->selectRaw('1')
                ->join('mata_pelajaran', 'mata_pelajaran.id', '=', 'penugasan_mengajar.mata_pelajaran_id')
                ->whereColumn('penugasan_mengajar.ptk_id', 'ptk.id')
                ->where('penugasan_mengajar.semester_id', $semester->getKey())
                ->where('mata_pelajaran.layanan', LayananMapel::Bk->value)
                ->berjalan())
            ->orderBy(User::query()->select('users.name')->whereColumn('users.id', 'ptk.user_id'))
            ->get();
    }

    /**
     * The teacher's groups of a subject of kind pilihan in the active
     * semester, with the subject loaded. Empty without an active semester.
     *
     * @return EloquentCollection<int, KelompokMapelPilihan>
     */
    public function kelompokSemesterAktif(Ptk $ptk): EloquentCollection
    {
        $semester = $this->periodeAkademik->semesterAktif();

        if ($semester === null) {
            return new EloquentCollection;
        }

        return KelompokMapelPilihan::query()
            ->with('mataPelajaran')
            ->where('semester_id', $semester->getKey())
            ->where('ptk_id', $ptk->getKey())
            ->orderBy('tingkat')
            ->orderBy('nama')
            ->get();
    }

    /**
     * Every member of the group, students who left included (history), with
     * the account loaded, by name.
     *
     * @return EloquentCollection<int, Siswa>
     */
    public function anggotaKelompok(KelompokMapelPilihan $kelompok): EloquentCollection
    {
        return Siswa::query()
            ->with('user')
            ->whereIn('id', AnggotaKelompokMapelPilihan::query()->select('siswa_id')->where('kelompok_id', $kelompok->getKey()))
            ->orderBy(User::query()->select('users.name')->whereColumn('users.id', 'siswa.user_id'))
            ->get();
    }

    /**
     * Id semua kelompok yang diikuti seorang siswa, semester apa pun, dalam
     * satu query. Baca polos, tanpa kunci.
     *
     * @return list<int>
     */
    public function idKelompokSiswa(Siswa $siswa): array
    {
        return AnggotaKelompokMapelPilihan::query()
            ->where('siswa_id', $siswa->getKey())
            ->pluck('kelompok_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Id kelompok yang diikuti setiap siswa yang diminta, semester apa pun,
     * dalam satu query (versi banyak siswa dari idKelompokSiswa). Siswa tanpa
     * kelompok tidak muncul. Baca polos, tanpa kunci.
     *
     * @param  list<int>  $siswaId
     * @return array<int, list<int>> siswa_id => daftar kelompok_id
     */
    public function idKelompokPerSiswa(array $siswaId): array
    {
        if ($siswaId === []) {
            return [];
        }

        $hasil = [];

        foreach (AnggotaKelompokMapelPilihan::query()->whereIn('siswa_id', $siswaId)->toBase()->get(['siswa_id', 'kelompok_id']) as $baris) {
            $hasil[(int) $baris->siswa_id][] = (int) $baris->kelompok_id;
        }

        return $hasil;
    }

    /**
     * Anggota aktif setiap kelompok yang diminta, dalam satu query, untuk
     * pemeriksaan yang menghitung banyak kelompok sekaligus (misalnya siswa
     * bentrok di roster). Siswa yang sudah keluar tidak dihitung; kelompok
     * tanpa anggota aktif tidak muncul. Baca polos, tanpa kunci.
     *
     * @param  list<int>  $kelompokId
     * @return array<int, list<int>> kelompok_id => daftar siswa_id
     */
    public function siswaAktifPerKelompok(array $kelompokId): array
    {
        if ($kelompokId === []) {
            return [];
        }

        $hasil = [];

        foreach (AnggotaKelompokMapelPilihan::query()
            ->join('siswa', 'siswa.id', '=', 'anggota_kelompok_mapel_pilihan.siswa_id')
            ->whereIn('anggota_kelompok_mapel_pilihan.kelompok_id', $kelompokId)
            ->where('siswa.status', StatusSiswa::Aktif->value)
            ->orderBy('anggota_kelompok_mapel_pilihan.siswa_id')
            ->toBase()
            ->get(['anggota_kelompok_mapel_pilihan.kelompok_id', 'anggota_kelompok_mapel_pilihan.siswa_id']) as $baris) {
            $hasil[(int) $baris->kelompok_id][] = (int) $baris->siswa_id;
        }

        return $hasil;
    }

    /**
     * The teaching load of every teacher in $semester: the JP of the
     * assignments running on the earlier of today and the semester's last
     * day (so a past semester is counted as it ended), and of the groups, their total, and whether a certified
     * teacher stays below BATAS_JP_SERTIFIKASI. Lists every active teacher,
     * and any other teacher who still has assignments or groups that
     * semester, by name.
     *
     * @return Collection<int, array{ptk: Ptk, jp_penugasan: int, jp_kelompok: int, total: int, di_bawah_24: bool}>
     */
    public function bebanMengajar(Semester $semester): Collection
    {
        return $this->queryBebanMengajar($semester)->get()
            ->map(fn (Ptk $ptk): array => self::baris($ptk))
            ->values()
            ->toBase();
    }

    /**
     * The figures of one row of queryBebanMengajar().
     *
     * @return array{ptk: Ptk, jp_penugasan: int, jp_kelompok: int, total: int, di_bawah_24: bool}
     */
    public static function baris(Ptk $ptk): array
    {
        $penugasan = (int) $ptk->getAttribute('jp_penugasan');
        $kelompok = (int) $ptk->getAttribute('jp_kelompok');
        $total = $penugasan + $kelompok;

        return [
            'ptk' => $ptk,
            'jp_penugasan' => $penugasan,
            'jp_kelompok' => $kelompok,
            'total' => $total,
            'di_bawah_24' => $ptk->sertifikasi && $total < self::BATAS_JP_SERTIFIKASI,
        ];
    }

    /**
     * The rows of bebanMengajar() as a query, for tables: teachers with
     * jp_penugasan and jp_kelompok selected.
     *
     * @return Builder<Ptk>
     */
    public function queryBebanMengajar(Semester $semester): Builder
    {
        $acuan = min($this->waktuSekolah->hariIni(), $semester->tanggal_selesai->toDateString());
        $penugasan = PenugasanMengajar::query()
            ->selectRaw('coalesce(sum(jp), 0)')
            ->whereColumn('penugasan_mengajar.ptk_id', 'ptk.id')
            ->where('penugasan_mengajar.semester_id', $semester->getKey())
            ->berjalan($acuan);
        $kelompok = KelompokMapelPilihan::query()
            ->selectRaw('coalesce(sum(jp), 0)')
            ->whereColumn('kelompok_mapel_pilihan.ptk_id', 'ptk.id')
            ->where('kelompok_mapel_pilihan.semester_id', $semester->getKey());

        return Ptk::query()
            ->with('user')
            ->select('ptk.*')
            ->selectSub($penugasan, 'jp_penugasan')
            ->selectSub($kelompok, 'jp_kelompok')
            ->where('ptk.jenis_ptk', JenisPtk::Guru->value)
            ->where(fn (Builder $query) => $query
                ->where('ptk.status', StatusPtk::Aktif->value)
                ->orWhereExists(PenugasanMengajar::query()->selectRaw('1')->whereColumn('penugasan_mengajar.ptk_id', 'ptk.id')->where('penugasan_mengajar.semester_id', $semester->getKey()))
                ->orWhereExists(KelompokMapelPilihan::query()->selectRaw('1')->whereColumn('kelompok_mapel_pilihan.ptk_id', 'ptk.id')->where('kelompok_mapel_pilihan.semester_id', $semester->getKey())))
            ->orderBy(User::query()->select('users.name')->whereColumn('users.id', 'ptk.user_id'));
    }
}
