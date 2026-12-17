<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The one standard way to read which rombel a student is in during the
 * active school year, and who is in a rombel. Attendance, journals and every
 * other module use this instead of querying penempatan_rombel themselves.
 * The active school year comes from PeriodeAkademik.
 */
class RombelSiswa
{
    public function __construct(private PeriodeAkademik $periodeAkademik) {}

    /**
     * The student's rombel in the active school year, or null when the
     * student has none or no school year is active.
     */
    public function rombelTahunAjaranAktif(Siswa $siswa): ?Rombel
    {
        $aktif = $this->periodeAkademik->tahunAjaranAktif();

        if ($aktif === null) {
            return null;
        }

        return PenempatanRombel::query()
            ->with('rombel.tahunAjaran')
            ->where('siswa_id', $siswa->getKey())
            ->where('tahun_ajaran_id', $aktif->getKey())
            ->first()
            ?->rombel;
    }

    /**
     * The student's rombel in the given school year, or null.
     */
    public function rombelDi(Siswa $siswa, int $tahunAjaranId): ?Rombel
    {
        return PenempatanRombel::query()
            ->with('rombel.tahunAjaran')
            ->where('siswa_id', $siswa->getKey())
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->first()
            ?->rombel;
    }

    /**
     * For list filters: students in $rombelId (any school year; the filter
     * offers only rombel of the active one).
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    public function diRombel(Builder $query, int $rombelId): Builder
    {
        return $query->whereHas('penempatanRombel', fn ($penempatan) => $penempatan->where('rombel_id', $rombelId));
    }

    /**
     * The student's rombel in that school year, read under a shared lock on
     * the placement, for a rule that depends on it (joining a group of a
     * subject of kind pilihan). Must run inside a transaction.
     */
    public function rombelDiTerkunci(Siswa $siswa, int $tahunAjaranId): ?Rombel
    {
        $penempatan = PenempatanRombel::query()
            ->where('siswa_id', $siswa->getKey())
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->sharedLock()
            ->first();

        return $penempatan?->rombel;
    }

    /**
     * For lists: students whose rombel in school year $tahunAjaranId has
     * tingkat $tingkat.
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    public function diTingkat(Builder $query, Tingkat $tingkat, int $tahunAjaranId): Builder
    {
        return $query->whereHas('penempatanRombel', fn ($penempatan) => $penempatan
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->whereHas('rombel', fn ($rombel) => $rombel->where('tingkat', $tingkat->value)));
    }

    /**
     * For list filters: students whose rombel in the active school year has
     * tingkat $tingkat. Without an active school year nobody matches.
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    public function diTingkatTahunAjaranAktif(Builder $query, Tingkat $tingkat): Builder
    {
        $aktifId = $this->periodeAkademik->tahunAjaranAktif()?->getKey();

        return $query->whereHas('penempatanRombel', fn ($penempatan) => $penempatan
            ->where('tahun_ajaran_id', $aktifId ?? 0)
            ->whereHas('rombel', fn ($rombel) => $rombel->where('tingkat', $tingkat->value)));
    }

    /**
     * Untuk daftar: siswa yang punya penempatan di tahun ajaran aktif, apa
     * pun statusnya (yang keluar atau lulus tetap ikut). Tanpa tahun ajaran
     * aktif tidak ada siswa yang cocok.
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    public function punyaPenempatanTahunAjaranAktif(Builder $query): Builder
    {
        $aktifId = $this->periodeAkademik->tahunAjaranAktif()?->getKey();

        return $query->whereHas('penempatanRombel', fn ($penempatan) => $penempatan->where('tahun_ajaran_id', $aktifId ?? 0));
    }

    /**
     * The rombel of the active school year, in display order, as id => "X-1",
     * for list filters.
     *
     * @return array<int, string>
     */
    public function opsiRombelTahunAjaranAktif(): array
    {
        $aktif = $this->periodeAkademik->tahunAjaranAktif();

        if ($aktif === null) {
            return [];
        }

        return Rombel::query()
            ->where('tahun_ajaran_id', $aktif->getKey())
            ->urutanTampilan()
            ->get()
            ->mapWithKeys(fn (Rombel $rombel): array => [$rombel->getKey() => $rombel->nama])
            ->all();
    }

    /**
     * For lists: load each student's placement in the active school year
     * (with its rombel) in one query, to be read with rombelTermuat().
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    public function denganRombelTahunAjaranAktif(Builder $query): Builder
    {
        $aktifId = $this->periodeAkademik->tahunAjaranAktif()?->getKey();

        return $query->with(['penempatanRombel' => fn ($penempatan) => $penempatan
            ->where('tahun_ajaran_id', $aktifId ?? 0)
            ->with('rombel')]);
    }

    /**
     * The rombel loaded by denganRombelTahunAjaranAktif(). Without that
     * loading it falls back to rombelTahunAjaranAktif(), never to an
     * unfiltered list of placements.
     */
    public function rombelTermuat(Siswa $siswa): ?Rombel
    {
        if (! $siswa->relationLoaded('penempatanRombel')) {
            return $this->rombelTahunAjaranAktif($siswa);
        }

        return $siswa->penempatanRombel->first()?->rombel;
    }

    /**
     * For lists: load each student's placement in school year
     * $tahunAjaranId (with its rombel) in one query, to be read with
     * rombelTermuatDi() for the same school year.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query  students, or rows with a siswa relation when $relasi is given
     * @return Builder<TModel>
     */
    public function denganRombelDi(Builder $query, int $tahunAjaranId, string $relasi = ''): Builder
    {
        $kunci = $relasi === '' ? 'penempatanRombel' : "{$relasi}.penempatanRombel";

        return $query->with([$kunci => fn ($penempatan) => $penempatan
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->with('rombel')]);
    }

    /**
     * The rombel loaded by denganRombelDi() for $tahunAjaranId. Without that
     * loading it falls back to rombelDi().
     */
    public function rombelTermuatDi(Siswa $siswa, int $tahunAjaranId): ?Rombel
    {
        if (! $siswa->relationLoaded('penempatanRombel')) {
            return $this->rombelDi($siswa, $tahunAjaranId);
        }

        return $siswa->penempatanRombel->firstWhere('tahun_ajaran_id', $tahunAjaranId)?->rombel;
    }

    /**
     * Everyone placed in the rombel, students who left included, by name.
     *
     * @return Collection<int, Siswa>
     */
    public function anggota(Rombel $rombel): Collection
    {
        return new Collection($this->queryAnggota($rombel)->get()->map(fn (PenempatanRombel $penempatan): Siswa => $penempatan->siswa)->all());
    }

    /**
     * Siswa aktif anggota rombel, urut nama (akun), lalu NIS sebagai angka
     * (NIS berbeda panjang tetap terurut), lalu id siswa sebagai pemutus
     * akhir. Satu-satunya sumber urutan ini untuk layar Daftar UID dan cetak
     * kartu. Baca polos, tanpa kunci.
     *
     * @return Collection<int, Siswa>
     */
    public function anggotaAktifBerurut(Rombel $rombel): Collection
    {
        $penempatan = $this->queryAnggota($rombel)
            ->whereHas('siswa', fn (Builder $siswa): Builder => $siswa->where('status', StatusSiswa::Aktif->value))
            ->orderByRaw("LPAD((select siswa.nis from siswa where siswa.id = penempatan_rombel.siswa_id), 20, '0')")
            ->orderBy('penempatan_rombel.siswa_id')
            ->get();

        return new Collection($penempatan->map(fn (PenempatanRombel $baris): Siswa => $baris->siswa)->all());
    }

    /**
     * The placements of the rombel's members (students who left included),
     * with each student and account loaded and ordered by name. For tables
     * that list the members, such as the Anggota list on the Rombel page.
     *
     * @return Builder<PenempatanRombel>
     */
    public function queryAnggota(Rombel $rombel): Builder
    {
        return PenempatanRombel::query()
            ->with('siswa.user')
            ->where('rombel_id', $rombel->getKey())
            ->orderBy(User::query()
                ->select('users.name')
                ->join('siswa', 'siswa.user_id', '=', 'users.id')
                ->whereColumn('siswa.id', 'penempatan_rombel.siswa_id'));
    }

    /**
     * Siswa aktif di setiap rombel yang diminta, dalam satu query, untuk
     * pemeriksaan yang menghitung banyak rombel sekaligus (misalnya siswa
     * bentrok di roster). Rombel tanpa siswa aktif tidak muncul. Baca polos,
     * tanpa kunci.
     *
     * @param  list<int>  $rombelId
     * @return array<int, list<int>> rombel_id => daftar siswa_id
     */
    public function siswaAktifPerRombel(array $rombelId): array
    {
        if ($rombelId === []) {
            return [];
        }

        $hasil = [];

        foreach (PenempatanRombel::query()
            ->join('siswa', 'siswa.id', '=', 'penempatan_rombel.siswa_id')
            ->whereIn('penempatan_rombel.rombel_id', $rombelId)
            ->where('siswa.status', StatusSiswa::Aktif->value)
            ->orderBy('penempatan_rombel.siswa_id')
            ->toBase()
            ->get(['penempatan_rombel.rombel_id', 'penempatan_rombel.siswa_id']) as $baris) {
            $hasil[(int) $baris->rombel_id][] = (int) $baris->siswa_id;
        }

        return $hasil;
    }

    /**
     * The placements of every active student in the active school year
     * (siswa_id and rombel_id), for attendance that expects each of them;
     * none without an active school year. A plain read, no lock.
     *
     * @return Builder<PenempatanRombel>
     */
    public function penempatanSiswaAktifTahunAjaranAktif(): Builder
    {
        $aktif = $this->periodeAkademik->tahunAjaranAktif();

        return PenempatanRombel::query()
            ->select('penempatan_rombel.*')
            ->join('siswa', 'siswa.id', '=', 'penempatan_rombel.siswa_id')
            ->where('penempatan_rombel.tahun_ajaran_id', $aktif?->getKey() ?? 0)
            ->where('siswa.status', StatusSiswa::Aktif->value);
    }

    /**
     * The active students placed in the rombel: the number that counts
     * against its capacity. A plain read, for display; a rule that enforces
     * the capacity uses jumlahSiswaAktifTerkunci().
     */
    public function jumlahSiswaAktif(Rombel $rombel): int
    {
        return $this->siswaAktifDi($rombel)->count();
    }

    /**
     * The same count as a locking read, for enforcing the capacity. Must run
     * inside a transaction. A plain read would use the transaction's snapshot
     * and could miss a placement another transaction committed meanwhile; a
     * locking read sees the latest committed rows, and the join (not a
     * subquery, which a lock does not reach) locks each student's status too.
     */
    public function jumlahSiswaAktifTerkunci(Rombel $rombel): int
    {
        return $this->siswaAktifDi($rombel)->sharedLock()->count();
    }

    /**
     * @return Builder<PenempatanRombel>
     */
    private function siswaAktifDi(Rombel $rombel): Builder
    {
        return PenempatanRombel::query()
            ->join('siswa', 'siswa.id', '=', 'penempatan_rombel.siswa_id')
            ->where('penempatan_rombel.rombel_id', $rombel->getKey())
            ->where('siswa.status', StatusSiswa::Aktif->value);
    }
}
