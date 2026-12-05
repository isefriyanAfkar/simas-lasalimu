<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;
use Throwable;

/**
 * The only place that writes groups of a subject of kind pilihan
 * (kelompok_mapel_pilihan) and their members.
 *
 * Group rules:
 * - only for the active semester or a later one; a group of an earlier
 *   semester is only read. Without an active semester nothing is written
 * - the subject is active and of kind pilihan; tingkat belongs to the
 *   school level; the teacher is an active PTK of kind guru
 * - nama ("BIO 1") is trimmed, inner whitespace collapsed, at most 30
 *   characters, unique per semester and subject (a locked check, and a
 *   unique index turned into a field error)
 * - jp is a whole number from 1 to 60; kapasitas is empty (no limit) or 1
 *   to 99, and never below the group's active members
 * - semester, tingkat and subject never change after creation; a group is
 *   deleted only while it has no members. Groups are formed again every
 *   semester: members are never copied
 *
 * Member rules:
 * - an active student placed, in the semester's school year, in a rombel of
 *   the group's tingkat (read through RombelSiswa)
 * - at most one group per subject per semester (a locked check, and a
 *   unique index); any number of subjects
 * - kapasitas is a hard limit counted with a locking read that joins siswa,
 *   active students only
 * - a member who leaves school stays as history: only an active student's
 *   membership is removed. Every change is logged explicitly with the
 *   student as subject
 *
 * Locks, in this order: the semester (shared), the subject (shared), the
 * teacher (shared, when one is chosen), the groups (for update: the
 * subject's groups in that semester when names are checked, else the one
 * group), the student (shared), the student's placement (shared), then the
 * members (the locking count, and the student's memberships for the
 * subject). The subject comes before the group because a member row
 * refers to it and MataPelajaranService holds the subjects while it counts
 * groups; the teacher comes before the groups because PtkService holds the
 * teacher while it counts them. No
 * identity lock (KunciIdentitas): a membership is data about a student in
 * another table, the same as attendance; the student's own writes take the
 * identity lock, the student row and the placement and never a group, so
 * no cycle can form. A student whose row an import is changing waits until
 * the import ends.
 */
class KelompokMapelPilihanService
{
    use DetectsConcurrencyErrors;

    public const string PESAN_COBA_LAGI = 'Sedang ada perubahan lain pada kelompok ini. Coba lagi untuk siswa ini.';

    private const int ATTEMPTS = 3;

    private const string INDEKS_ANGGOTA = 'anggota_kelompok_satu_per_mapel';

    public function __construct(
        private PeriodeAkademik $periodeAkademik,
        private RombelSiswa $rombelSiswa,
    ) {}

    /**
     * @param  array<string, mixed>  $data  semester_id, tingkat, mata_pelajaran_id, nama, ptk_id, jp, kapasitas
     *
     * @throws ValidationException
     */
    public function buat(User $pelaku, array $data): KelompokMapelPilihan
    {
        return KeunikanDatabase::jaga(self::indeksNama(), fn (): KelompokMapelPilihan => DB::transaction(function () use ($data): KelompokMapelPilihan {
            $semester = $this->kunciSemesterTerbuka($data['semester_id'] ?? null);
            $data = self::normalkan($data);
            $mapel = is_numeric($data['mata_pelajaran_id'] ?? null) ? MataPelajaran::query()->whereKey((int) $data['mata_pelajaran_id'])->sharedLock()->first() : null;
            $ptk = $this->kunciPtk($data['ptk_id'] ?? null);

            if ($mapel !== null) {
                KelompokMapelPilihan::query()->where('semester_id', $semester->getKey())->where('mata_pelajaran_id', $mapel->getKey())->lockForUpdate()->get(['id']);
            }

            $validator = $this->validator($data, $semester, $mapel, $ptk, null, true);
            $valid = $validator->validate();

            return KelompokMapelPilihan::create([
                'semester_id' => (int) $semester->getKey(),
                'tingkat' => Tingkat::from((int) $valid['tingkat']),
                'mata_pelajaran_id' => (int) $valid['mata_pelajaran_id'],
                'nama' => $valid['nama'],
                'ptk_id' => (int) $valid['ptk_id'],
                'jp' => (int) $valid['jp'],
                'kapasitas' => self::angkaAtauNull($valid['kapasitas'] ?? null),
            ]);
        }, self::ATTEMPTS));
    }

    /**
     * Changes nama, teacher, jp and kapasitas; semester, tingkat and subject
     * stay.
     *
     * @param  array<string, mixed>  $data  nama, ptk_id, jp, kapasitas
     *
     * @throws ValidationException
     * @throws PelanggaranAturanAkademik
     */
    public function ubah(User $pelaku, KelompokMapelPilihan $kelompok, array $data): KelompokMapelPilihan
    {
        return KeunikanDatabase::jaga(self::indeksNama(), fn (): KelompokMapelPilihan => DB::transaction(function () use ($kelompok, $data): KelompokMapelPilihan {
            $terkunci = $this->kunciKelompokTerbuka($kelompok, $data['ptk_id'] ?? null, semuaKelompokMapel: true);
            $data = [...self::normalkan($data), 'semester_id' => $terkunci->semester_id, 'tingkat' => $terkunci->tingkat->value, 'mata_pelajaran_id' => $terkunci->mata_pelajaran_id];
            $ptk = is_numeric($data['ptk_id'] ?? null) ? Ptk::query()->find((int) $data['ptk_id']) : null;

            $validator = $this->validator($data, $terkunci->semester, $terkunci->mataPelajaran, $ptk, $terkunci, false);
            $validator->after(function (ValidatorInstance $validator) use ($data, $terkunci): void {
                $kapasitas = self::angkaAtauNull($data['kapasitas'] ?? null);

                if ($validator->errors()->has('kapasitas') || $kapasitas === null) {
                    return;
                }

                $aktif = $this->jumlahAnggotaAktifTerkunci($terkunci);

                if ($kapasitas < $aktif) {
                    $validator->errors()->add('kapasitas', "Kapasitas tidak boleh kurang dari jumlah anggota aktif ({$aktif}).");
                }
            });
            $valid = $validator->validate();

            $terkunci->update([
                'nama' => $valid['nama'],
                'ptk_id' => (int) $valid['ptk_id'],
                'jp' => (int) $valid['jp'],
                'kapasitas' => self::angkaAtauNull($valid['kapasitas'] ?? null),
            ]);

            return $kelompok->refresh();
        }, self::ATTEMPTS));
    }

    /**
     * Menghapus kelompok yang belum punya anggota dan belum dipakai roster
     * (versi apa pun). Keduanya dihitung dengan baca berkunci sesudah
     * kelompoknya dikunci.
     *
     * @throws PelanggaranAturanAkademik
     */
    public function hapus(User $pelaku, KelompokMapelPilihan $kelompok): void
    {
        DB::transaction(function () use ($kelompok): void {
            $terkunci = $this->kunciKelompokTerbuka($kelompok);
            $jumlah = $terkunci->anggota()->sharedLock()->count();

            if ($jumlah > 0) {
                throw PelanggaranAturanAkademik::kelompokPunyaAnggota($terkunci->nama, $jumlah);
            }

            $jamRoster = EntriRoster::query()->where('kelompok_mapel_pilihan_id', $terkunci->getKey())->sharedLock()->count();

            if ($jamRoster > 0) {
                throw PelanggaranAturanAkademik::kelompokDipakaiRoster($terkunci->nama, $jamRoster);
            }

            $terkunci->delete();
        });
    }

    /**
     * @throws PelanggaranAturanAkademik
     */
    public function tambahAnggota(User $pelaku, KelompokMapelPilihan $kelompok, Siswa $siswa): AnggotaKelompokMapelPilihan
    {
        try {
            return DB::transaction(function () use ($pelaku, $kelompok, $siswa): AnggotaKelompokMapelPilihan {
                $terkunci = $this->kunciKelompokTerbuka($kelompok);
                $siswaTerkunci = Siswa::query()->whereKey($siswa->getKey())->sharedLock()->firstOrFail();
                $nama = $siswaTerkunci->user->name;

                if ($siswaTerkunci->status !== StatusSiswa::Aktif) {
                    throw PelanggaranAturanAkademik::siswaTidakAktifUntukKelompok($nama);
                }

                $tahunAjaran = $terkunci->semester->tahunAjaran;
                $rombel = $this->rombelSiswa->rombelDiTerkunci($siswaTerkunci, (int) $tahunAjaran->getKey());

                if ($rombel === null) {
                    throw PelanggaranAturanAkademik::siswaBelumPunyaRombelUntukKelompok($nama, $tahunAjaran->nama);
                }

                if ($rombel->tingkat !== $terkunci->tingkat) {
                    throw PelanggaranAturanAkademik::siswaBedaTingkat($nama, $rombel->nama, $terkunci->tingkat->label());
                }

                if ($terkunci->kapasitas !== null && $this->jumlahAnggotaAktifTerkunci($terkunci) >= $terkunci->kapasitas) {
                    throw PelanggaranAturanAkademik::kelompokPenuh($terkunci->nama, $terkunci->kapasitas);
                }

                $lain = AnggotaKelompokMapelPilihan::query()
                    ->with('kelompok')
                    ->where('semester_id', $terkunci->semester_id)
                    ->where('mata_pelajaran_id', $terkunci->mata_pelajaran_id)
                    ->where('siswa_id', $siswaTerkunci->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($lain !== null) {
                    throw PelanggaranAturanAkademik::siswaSudahDiKelompok($nama, $lain->kelompok->nama, "{$terkunci->mataPelajaran->kode} {$terkunci->mataPelajaran->nama}");
                }

                $anggota = AnggotaKelompokMapelPilihan::create([
                    'kelompok_id' => (int) $terkunci->getKey(),
                    'semester_id' => $terkunci->semester_id,
                    'mata_pelajaran_id' => $terkunci->mata_pelajaran_id,
                    'siswa_id' => (int) $siswaTerkunci->getKey(),
                ]);

                $this->catat(AksiAkademik::SiswaMasukKelompokPilihan, $pelaku, $siswaTerkunci, $terkunci);

                return $anggota;
            }, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            if (str_contains($exception->getMessage(), "'".self::INDEKS_ANGGOTA."'")) {
                throw PelanggaranAturanAkademik::siswaBaruSajaMasukKelompokLain($siswa->user->name);
            }

            throw $exception;
        }
    }

    /**
     * Adds each student on its own, so one failure does not undo the others;
     * the reason is reported per student. A deadlock or lock timeout that
     * outlasts the retries is reported for that student ("coba lagi").
     *
     * @param  iterable<Siswa>  $siswa
     * @return array{berhasil: list<int>, gagal: array<int, string>}
     */
    public function tambahAnggotaBanyak(User $pelaku, KelompokMapelPilihan $kelompok, iterable $siswa): array
    {
        $berhasil = [];
        $gagal = [];

        foreach ($siswa as $satu) {
            try {
                $this->tambahAnggota($pelaku, $kelompok, $satu);
                $berhasil[] = (int) $satu->getKey();
            } catch (PelanggaranAturanAkademik $exception) {
                $gagal[(int) $satu->getKey()] = $exception->getMessage();
            } catch (Throwable $exception) {
                if (! $this->causedByConcurrencyError($exception)) {
                    throw $exception;
                }

                $gagal[(int) $satu->getKey()] = self::PESAN_COBA_LAGI;
            }
        }

        return ['berhasil' => $berhasil, 'gagal' => $gagal];
    }

    /**
     * Takes an active student out of a group (a mistake); a student who left
     * school stays as history.
     *
     * @throws PelanggaranAturanAkademik
     */
    public function keluarkanAnggota(User $pelaku, AnggotaKelompokMapelPilihan $anggota): void
    {
        DB::transaction(function () use ($pelaku, $anggota): void {
            $kelompok = $this->kunciKelompokTerbuka($anggota->kelompok);
            $siswa = Siswa::query()->whereKey($anggota->siswa_id)->sharedLock()->firstOrFail();
            $terkunci = AnggotaKelompokMapelPilihan::query()->whereKey($anggota->getKey())->lockForUpdate()->firstOrFail();

            if ($siswa->status !== StatusSiswa::Aktif) {
                throw PelanggaranAturanAkademik::keanggotaanAdalahRiwayat($siswa->user->name);
            }

            $terkunci->delete();
            $this->catat(AksiAkademik::SiswaKeluarKelompokPilihan, $pelaku, $siswa, $kelompok);
        });
    }

    /**
     * For PenempatanRombelService, inside its transaction after it locked
     * the student: the names of the groups the student is in for a semester
     * of $tahunAjaranId that is still open (the active semester or later),
     * read under a shared lock on the memberships. The groups' rows are not
     * locked, so the placement's lock order (identity lock, student, rombel,
     * placement) never meets a group lock. Empty without an active semester.
     *
     * @return list<string>
     */
    public function kelompokTerbukaSiswaTerkunci(Siswa $siswa, int $tahunAjaranId): array
    {
        $aktif = $this->periodeAkademik->semesterAktif();

        if ($aktif === null) {
            return [];
        }

        $kelompokId = AnggotaKelompokMapelPilihan::query()
            ->where('siswa_id', $siswa->getKey())
            ->whereIn('semester_id', Semester::query()->select('id')
                ->where('tahun_ajaran_id', $tahunAjaranId)
                ->whereDate('tanggal_mulai', '>=', $aktif->tanggal_mulai->toDateString()))
            ->sharedLock()
            ->pluck('kelompok_id');

        return KelompokMapelPilihan::query()->whereKey($kelompokId)->orderBy('nama')->pluck('nama')->all();
    }

    /**
     * For RombelService, inside its transaction after it locked the rombel
     * rows: how many of the rombel's students (those who left included,
     * read through RombelSiswa) are in a group of an open semester (the
     * active one or later) of the rombel's school year, and the names of
     * those groups. Read under a shared lock on the memberships; the groups'
     * rows are not locked. Without an active semester nobody counts.
     *
     * @return array{jumlah_siswa: int, kelompok: list<string>}
     */
    public function keanggotaanTerbukaRombelTerkunci(Rombel $rombel): array
    {
        $aktif = $this->periodeAkademik->semesterAktif();

        if ($aktif === null) {
            return ['jumlah_siswa' => 0, 'kelompok' => []];
        }

        $anggota = AnggotaKelompokMapelPilihan::query()
            ->whereIn('siswa_id', $this->rombelSiswa->queryAnggota($rombel)->reorder()->select('penempatan_rombel.siswa_id'))
            ->whereIn('semester_id', Semester::query()->select('id')
                ->where('tahun_ajaran_id', $rombel->tahun_ajaran_id)
                ->whereDate('tanggal_mulai', '>=', $aktif->tanggal_mulai->toDateString()))
            ->sharedLock()
            ->get(['siswa_id', 'kelompok_id']);

        return [
            'jumlah_siswa' => $anggota->pluck('siswa_id')->unique()->count(),
            'kelompok' => KelompokMapelPilihan::query()->whereKey($anggota->pluck('kelompok_id')->unique()->all())->orderBy('nama')->pluck('nama')->all(),
        ];
    }

    /**
     * For SiswaService::aktifkanKembali(), inside its transaction after it
     * locked the student: a returning student counts against the capacity
     * of every group they are in for an open semester (the active one or
     * later) again, so each must still have room. Counted with a locking
     * read; the groups' rows are not locked (see
     * kelompokTerbukaSiswaTerkunci()). Without an active semester nothing is
     * checked.
     *
     * @throws PelanggaranAturanAkademik
     */
    public function pastikanMuatUntukAktifKembali(Siswa $siswa): void
    {
        $aktif = $this->periodeAkademik->semesterAktif();

        if ($aktif === null) {
            return;
        }

        $kelompokId = AnggotaKelompokMapelPilihan::query()
            ->where('siswa_id', $siswa->getKey())
            ->whereIn('semester_id', Semester::query()->select('id')->whereDate('tanggal_mulai', '>=', $aktif->tanggal_mulai->toDateString()))
            ->sharedLock()
            ->pluck('kelompok_id');

        foreach (KelompokMapelPilihan::query()->whereKey($kelompokId)->whereNotNull('kapasitas')->orderBy('id')->get() as $kelompok) {
            if ($this->jumlahAnggotaAktifTerkunci($kelompok) >= (int) $kelompok->kapasitas) {
                throw PelanggaranAturanAkademik::kelompokPenuh($kelompok->nama, (int) $kelompok->kapasitas);
            }
        }
    }

    /**
     * The students who may still join the group, for the screen: active,
     * placed in a rombel of the group's tingkat in its school year (only
     * $rombelId when given), and not yet in a group of its subject this
     * semester. As id => "NIS Nama (XI-A)".
     *
     * @return array<int, string>
     */
    public function opsiSiswa(KelompokMapelPilihan $kelompok, ?int $rombelId = null): array
    {
        $tahunAjaranId = (int) $kelompok->semester->tahun_ajaran_id;
        $query = Siswa::query()->with('user')->where('status', StatusSiswa::Aktif->value)
            ->whereNotIn('id', AnggotaKelompokMapelPilihan::query()->select('siswa_id')
                ->where('semester_id', $kelompok->semester_id)
                ->where('mata_pelajaran_id', $kelompok->mata_pelajaran_id));
        $query = $rombelId === null
            ? $this->rombelSiswa->diTingkat($query, $kelompok->tingkat, $tahunAjaranId)
            : $this->rombelSiswa->diRombel($query, $rombelId);

        return $this->rombelSiswa->denganRombelDi($query, $tahunAjaranId)->orderBy('nis')->get()
            ->mapWithKeys(function (Siswa $siswa) use ($tahunAjaranId): array {
                $rombel = $this->rombelSiswa->rombelTermuatDi($siswa, $tahunAjaranId);

                return [(int) $siswa->getKey() => "{$siswa->nis} {$siswa->user->name}".($rombel === null ? '' : " ({$rombel->nama})")];
            })
            ->all();
    }

    /**
     * Whether the group's semester is the active one or later, so it may
     * still be changed.
     */
    public function terbuka(KelompokMapelPilihan $kelompok): bool
    {
        $aktif = $this->periodeAkademik->semesterAktif();

        return $aktif !== null && $kelompok->semester->tanggal_mulai->gte($aktif->tanggal_mulai);
    }

    /**
     * For lists of groups: the number of active members of each group as
     * anggota_aktif, in the same query.
     *
     * @param  Builder<KelompokMapelPilihan>  $query
     * @return Builder<KelompokMapelPilihan>
     */
    public function denganJumlahAnggotaAktif(Builder $query): Builder
    {
        return $query->withCount(['anggota as anggota_aktif' => fn (Builder $anggota) => $anggota
            ->whereHas('siswa', fn (Builder $siswa) => $siswa->where('status', StatusSiswa::Aktif->value))]);
    }

    /**
     * For the member list of a group: how many groups of a subject of kind
     * pilihan each member's student is in that semester, as jumlah_pilihan,
     * in the same query.
     *
     * @param  Builder<AnggotaKelompokMapelPilihan>  $query
     * @return Builder<AnggotaKelompokMapelPilihan>
     */
    public function denganJumlahPilihan(Builder $query): Builder
    {
        return $query->addSelect(['jumlah_pilihan' => AnggotaKelompokMapelPilihan::query()
            ->from('anggota_kelompok_mapel_pilihan', 'lain')
            ->selectRaw('count(*)')
            ->whereColumn('lain.semester_id', 'anggota_kelompok_mapel_pilihan.semester_id')
            ->whereColumn('lain.siswa_id', 'anggota_kelompok_mapel_pilihan.siswa_id')]);
    }

    /**
     * The group's active members, a plain read for display.
     */
    public function jumlahAnggotaAktif(KelompokMapelPilihan $kelompok): int
    {
        return $this->anggotaAktif($kelompok)->count();
    }

    private function jumlahAnggotaAktifTerkunci(KelompokMapelPilihan $kelompok): int
    {
        return $this->anggotaAktif($kelompok)->sharedLock()->count();
    }

    /**
     * @return Builder<AnggotaKelompokMapelPilihan>
     */
    private function anggotaAktif(KelompokMapelPilihan $kelompok): Builder
    {
        return AnggotaKelompokMapelPilihan::query()
            ->join('siswa', 'siswa.id', '=', 'anggota_kelompok_mapel_pilihan.siswa_id')
            ->where('anggota_kelompok_mapel_pilihan.kelompok_id', $kelompok->getKey())
            ->where('siswa.status', StatusSiswa::Aktif->value);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validator(array $data, Semester $semester, ?MataPelajaran $mapel, ?Ptk $ptk, ?KelompokMapelPilihan $abaikan, bool $periksaMapel): ValidatorInstance
    {
        $validator = Validator::make($data, [
            'tingkat' => ['required', 'integer', 'between:1,12'],
            'mata_pelajaran_id' => ['required'],
            'nama' => ['required', 'string', 'max:30'],
            'ptk_id' => ['required'],
            'jp' => ['required', 'integer', 'between:1,60'],
            'kapasitas' => ['nullable', 'integer', 'between:1,99'],
        ], [], [
            'tingkat' => 'tingkat',
            'mata_pelajaran_id' => 'mata pelajaran',
            'nama' => 'nama kelompok',
            'ptk_id' => 'guru',
            'jp' => 'JP',
            'kapasitas' => 'kapasitas',
        ]);

        $validator->after(function (ValidatorInstance $validator) use ($data, $semester, $mapel, $ptk, $abaikan, $periksaMapel): void {
            if ($periksaMapel && ! $validator->errors()->has('tingkat')) {
                $jenjang = app(PengaturanSekolah::class)->jenjang;
                $tingkat = Tingkat::from((int) $data['tingkat']);

                if ($jenjang === null || ! in_array($tingkat, Tingkat::untukJenjang($jenjang), true)) {
                    $validator->errors()->add('tingkat', "Tingkat {$tingkat->label()} tidak ada di jenjang ".($jenjang === null ? 'yang belum diisi' : $jenjang->value).'.');
                }
            }

            if ($periksaMapel && ! $validator->errors()->has('mata_pelajaran_id')) {
                $galat = match (true) {
                    $mapel === null => 'Pilih mata pelajaran.',
                    ! $mapel->status_aktif => "{$mapel->kode} {$mapel->nama} sedang tidak aktif.",
                    $mapel->jenis !== JenisMapel::Pilihan => "{$mapel->kode} {$mapel->nama} bukan mapel pilihan. Ubah jenisnya di menu Mata Pelajaran kalau memang mapel pilihan.",
                    default => null,
                };

                if ($galat !== null) {
                    $validator->errors()->add('mata_pelajaran_id', $galat);
                }
            }

            if (! $validator->errors()->has('ptk_id')) {
                $galat = match (true) {
                    $ptk === null => 'Pilih guru.',
                    $ptk->jenis_ptk !== JenisPtk::Guru => "{$ptk->nama_lengkap} bukan guru, jadi tidak bisa ditugaskan mengajar.",
                    $ptk->status !== StatusPtk::Aktif => "{$ptk->nama_lengkap} tidak aktif (status {$ptk->status->label()}), jadi tidak bisa ditugaskan mengajar.",
                    default => null,
                };

                if ($galat !== null) {
                    $validator->errors()->add('ptk_id', $galat);
                }
            }

            if (! $validator->errors()->has('nama') && $mapel !== null) {
                $kembar = KelompokMapelPilihan::query()
                    ->where('semester_id', $semester->getKey())
                    ->where('mata_pelajaran_id', $mapel->getKey())
                    ->where('nama', $data['nama'])
                    ->when($abaikan, fn ($query) => $query->whereKeyNot($abaikan?->getKey()))
                    ->first();

                if ($kembar !== null) {
                    $validator->errors()->add('nama', "Kelompok {$kembar->nama} sudah ada untuk {$mapel->kode} {$mapel->nama} di semester ini.");
                }
            }
        });

        return $validator;
    }

    /**
     * @throws ValidationException
     */
    private function kunciSemesterTerbuka(mixed $semesterId): Semester
    {
        $aktif = $this->periodeAkademik->semesterAktif();

        if ($aktif === null) {
            throw ValidationException::withMessages(['semester_id' => PelanggaranAturanAkademik::belumAdaSemesterAktif()->getMessage()]);
        }

        $semester = is_numeric($semesterId) ? Semester::query()->whereKey((int) $semesterId)->sharedLock()->first() : null;

        if ($semester === null) {
            throw ValidationException::withMessages(['semester_id' => 'Pilih semester.']);
        }

        if ($semester->tanggal_mulai->lt($aktif->tanggal_mulai)) {
            throw ValidationException::withMessages(['semester_id' => 'Semester '.AktivitasAkademik::label($semester).' sudah lewat. Kelompok hanya bisa diubah untuk semester aktif atau sesudahnya.']);
        }

        return $semester;
    }

    /**
     * The semester (shared), then the group (for update); refuses a group of
     * an earlier semester, or any group without an active semester.
     *
     * @throws PelanggaranAturanAkademik
     */
    private function kunciKelompokTerbuka(KelompokMapelPilihan $kelompok, mixed $ptkId = null, bool $semuaKelompokMapel = false): KelompokMapelPilihan
    {
        Semester::query()->whereKey($kelompok->semester_id)->sharedLock()->first(['id']);
        MataPelajaran::query()->whereKey($kelompok->mata_pelajaran_id)->sharedLock()->first(['id']);

        if ($ptkId !== null) {
            $this->kunciPtk($ptkId);
        }

        if ($semuaKelompokMapel) {
            KelompokMapelPilihan::query()->where('semester_id', $kelompok->semester_id)->where('mata_pelajaran_id', $kelompok->mata_pelajaran_id)->orderBy('id')->lockForUpdate()->get(['id']);
        }

        $terkunci = KelompokMapelPilihan::query()->whereKey($kelompok->getKey())->lockForUpdate()->firstOrFail();

        if ($this->periodeAkademik->semesterAktif() === null) {
            throw PelanggaranAturanAkademik::belumAdaSemesterAktif();
        }

        if (! $this->terbuka($terkunci)) {
            throw PelanggaranAturanAkademik::semesterKelompokSudahLewat(AktivitasAkademik::label($terkunci->semester));
        }

        return $terkunci;
    }

    private function kunciPtk(mixed $ptkId): ?Ptk
    {
        return is_numeric($ptkId) ? Ptk::query()->whereKey((int) $ptkId)->sharedLock()->first() : null;
    }

    private function catat(AksiAkademik $aksi, User $pelaku, Siswa $siswa, KelompokMapelPilihan $kelompok): void
    {
        activity(AktivitasAkademik::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($siswa)
            ->event($aksi->value)
            ->withChanges(['attributes' => ['kelompok' => AktivitasAkademik::label($kelompok)]])
            ->log($aksi->label());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function normalkan(array $data): array
    {
        if (is_string($data['nama'] ?? null)) {
            $data['nama'] = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $data['nama']));
        }

        if (($data['kapasitas'] ?? null) === '') {
            $data['kapasitas'] = null;
        }

        return $data;
    }

    private static function angkaAtauNull(mixed $nilai): ?int
    {
        return $nilai === null || $nilai === '' ? null : (int) $nilai;
    }

    /**
     * @return array<string, array{string, string}>
     */
    private static function indeksNama(): array
    {
        return ['kelompok_mapel_pilihan_unik' => ['nama', 'Kelompok dengan nama ini baru saja dibuat pengguna lain. Periksa daftar, lalu simpan lagi.']];
    }
}
