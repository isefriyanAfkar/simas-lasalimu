<?php

namespace App\Domains\Academic\Services;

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
     * Nomor setiap kelompok sebuah semester untuk labelnya ("BIO 2"):
     * dihitung per tingkat dan mapel, urut nama kelompok secara alami
     * ("BIO 2" sebelum "BIO 10"), lalu id; null kalau kelompok itu
     * satu-satunya untuk tingkat dan mapelnya. Satu query, baca polos tanpa
     * kunci.
     *
     * @return array<int, int|null> id kelompok => nomor
     */
    public function nomorKelompok(int $semesterId): array
    {
        $perMapel = [];

        foreach (KelompokMapelPilihan::query()->where('semester_id', $semesterId)->get(['id', 'tingkat', 'mata_pelajaran_id', 'nama']) as $kelompok) {
            $perMapel["{$kelompok->tingkat->value}-{$kelompok->mata_pelajaran_id}"][] = $kelompok;
        }

        $nomor = [];

        foreach ($perMapel as $daftar) {
            usort($daftar, fn (KelompokMapelPilihan $a, KelompokMapelPilihan $b): int => strnatcasecmp($a->nama, $b->nama) ?: (int) $a->getKey() <=> (int) $b->getKey());

            foreach ($daftar as $urutan => $kelompok) {
                $nomor[(int) $kelompok->getKey()] = count($daftar) === 1 ? null : $urutan + 1;
            }
        }

        return $nomor;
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
