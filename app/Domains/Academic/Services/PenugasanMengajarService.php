<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes teaching assignments (penugasan_mengajar).
 *
 * Rules:
 * - only for the active semester or a later one; an assignment of an
 *   earlier semester is only read. Without an active semester nothing is
 *   written
 * - the rombel belongs to the semester's school year (also a foreign key on
 *   both columns); tahun_ajaran_id copies it
 * - the teacher is a PTK of kind guru whose status is aktif when assigned
 * - the subject is active and not of kind pilihan. A subject of kind
 *   pilihan is taught to groups of students who chose it
 *   (KelompokMapelPilihan), never per rombel, so its JP is never counted
 *   twice in the workload. A school with a package system (a whole rombel
 *   takes the same subject of kind pilihan) uses one group whose members
 *   are all students of that rombel
 * - jp (planned hours per week) is a whole number from 1 to 60, required
 * - one rombel and subject may have several teachers, each with its own
 *   jp; a semester, rombel, subject and teacher appear at most once (a
 *   locked check, and a unique index turned into a field error by
 *   KeunikanDatabase)
 * - an assignment is ended with a date inside its semester and a reason
 *   (logged explicitly); the replacement teacher is a new assignment
 * - an assignment may be deleted only while nothing uses it
 *   (pemakaian(); class journals will be counted there)
 *
 * Every write locks, in this order: the semester (shared), the rombel
 * (shared), the subjects (shared, by id), the teachers (shared, by id), then
 * the assignments of that semester, rombel and subjects (for update). No
 * identity lock: this is no identity data. PtkService locks the account
 * lock and then PTK rows and never assignments; RombelService::delete and
 * MataPelajaranService lock their own row and then count assignments, the
 * same direction as here, so no cycle can form.
 */
class PenugasanMengajarService
{
    /**
     * Two first saves into an empty range can deadlock on the gap lock; the
     * retry then sees the other row and fails validation.
     */
    private const int ATTEMPTS = 3;

    private const string PESAN_BARU_SAJA_DIBUAT = 'Penugasan ini baru saja dibuat pengguna lain. Periksa daftar, lalu simpan lagi.';

    public function __construct(private PeriodeAkademik $periodeAkademik) {}

    /**
     * @param  array<string, mixed>  $data  semester_id, rombel_id, mata_pelajaran_id, ptk_id, jp
     *
     * @throws ValidationException
     */
    public function tambah(User $pelaku, array $data): PenugasanMengajar
    {
        return KeunikanDatabase::jaga(['penugasan_mengajar_unik' => ['ptk_id', self::PESAN_BARU_SAJA_DIBUAT]], fn (): PenugasanMengajar => DB::transaction(
            fn (): PenugasanMengajar => $this->simpan($data, [$data], fn (int $indeks, string $field): string => $field)->sole(),
            self::ATTEMPTS,
        ));
    }

    /**
     * Several subjects for one rombel at once, all or nothing. A row's error
     * is reported on "baris.<index>.<field>".
     *
     * @param  array<string, mixed>  $data  semester_id, rombel_id, baris: list of {mata_pelajaran_id, ptk_id, jp}
     * @return Collection<int, PenugasanMengajar>
     *
     * @throws ValidationException
     */
    public function tambahBanyak(User $pelaku, array $data): Collection
    {
        $baris = is_array($data['baris'] ?? null) ? array_values($data['baris']) : [];

        if ($baris === []) {
            throw ValidationException::withMessages(['baris' => 'Isi paling sedikit satu mata pelajaran.']);
        }

        return KeunikanDatabase::jaga(['penugasan_mengajar_unik' => ['baris', self::PESAN_BARU_SAJA_DIBUAT]], fn (): Collection => DB::transaction(
            fn (): Collection => $this->simpan($data, $baris, fn (int $indeks, string $field): string => "baris.{$indeks}.{$field}"),
            self::ATTEMPTS,
        ));
    }

    /**
     * @throws ValidationException
     * @throws PelanggaranAturanAkademik
     */
    public function ubahJp(User $pelaku, PenugasanMengajar $penugasan, mixed $jp): PenugasanMengajar
    {
        return DB::transaction(function () use ($penugasan, $jp): PenugasanMengajar {
            $terkunci = $this->kunciPenugasanTerbuka($penugasan);
            $galat = $this->galatJp($jp);

            if ($galat !== null) {
                throw ValidationException::withMessages(['jp' => $galat]);
            }

            $terkunci->update(['jp' => (int) $jp]);

            return $penugasan->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data  tanggal_selesai (Y-m-d), catatan_selesai
     *
     * @throws ValidationException
     * @throws PelanggaranAturanAkademik
     */
    public function akhiri(User $pelaku, PenugasanMengajar $penugasan, array $data): PenugasanMengajar
    {
        return DB::transaction(function () use ($pelaku, $penugasan, $data): PenugasanMengajar {
            $terkunci = $this->kunciPenugasanTerbuka($penugasan);

            if ($terkunci->tanggal_selesai !== null) {
                throw PelanggaranAturanAkademik::penugasanSudahDiakhiri($terkunci->tanggal_selesai->toDateString());
            }

            $semester = $terkunci->semester;
            $mulai = $semester->tanggal_mulai->toDateString();
            $selesai = $semester->tanggal_selesai->toDateString();

            if (is_string($data['catatan_selesai'] ?? null)) {
                $data['catatan_selesai'] = trim($data['catatan_selesai']);
            }

            /** @var array{tanggal_selesai: string, catatan_selesai: string} $valid */
            $valid = Validator::make($data, [
                'tanggal_selesai' => ['bail', 'required', 'date_format:Y-m-d', "after_or_equal:{$mulai}", "before_or_equal:{$selesai}"],
                'catatan_selesai' => ['required', 'string', 'max:500'],
            ], [
                'tanggal_selesai.after_or_equal' => "Tanggal selesai harus di dalam semester ({$mulai} sampai {$selesai}).",
                'tanggal_selesai.before_or_equal' => "Tanggal selesai harus di dalam semester ({$mulai} sampai {$selesai}).",
            ], [
                'tanggal_selesai' => 'tanggal selesai',
                'catatan_selesai' => 'catatan',
            ])->validate();

            $terkunci->update($valid);

            activity(AktivitasAkademik::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event(AksiAkademik::PenugasanMengajarDiakhiri->value)
                ->withChanges(['attributes' => $valid])
                ->log(AksiAkademik::PenugasanMengajarDiakhiri->label());

            return $penugasan->refresh();
        });
    }

    /**
     * @throws PelanggaranAturanAkademik
     */
    public function hapus(User $pelaku, PenugasanMengajar $penugasan): void
    {
        DB::transaction(function () use ($penugasan): void {
            $terkunci = $this->kunciPenugasanTerbuka($penugasan);

            foreach ($this->pemakaian($terkunci) as $apa => $jumlah) {
                if ($jumlah > 0) {
                    throw PelanggaranAturanAkademik::penugasanDipakai($apa, $jumlah);
                }
            }

            $terkunci->delete();
        });
    }

    /**
     * The semesters assignments may be written for, newest first: the
     * active one and the later ones, as id => "Ganjil 2026/2027".
     *
     * @return array<int, string>
     */
    public function opsiSemester(): array
    {
        $aktif = $this->periodeAkademik->semesterAktif();

        if ($aktif === null) {
            return [];
        }

        return Semester::query()
            ->with('tahunAjaran')
            ->whereDate('tanggal_mulai', '>=', $aktif->tanggal_mulai)
            ->orderByDesc('tanggal_mulai')
            ->get()
            ->mapWithKeys(fn (Semester $semester): array => [(int) $semester->getKey() => AktivitasAkademik::label($semester)])
            ->all();
    }

    /**
     * Whether the semester is the active one or later, so its assignments
     * may still be changed.
     */
    public function semesterTerbuka(Semester $semester): bool
    {
        $aktif = $this->periodeAkademik->semesterAktif();

        return $aktif !== null && $semester->tanggal_mulai->gte($aktif->tanggal_mulai);
    }

    /**
     * What uses an assignment, as label => count. Nothing yet; class
     * journals (jurnal kelas) will refer to assignments and are counted
     * here, under a lock, before an assignment is deleted.
     *
     * @return array<string, int>
     */
    private function pemakaian(PenugasanMengajar $penugasan): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<mixed>  $baris
     * @param  Closure(int, string): string  $kunciGalat
     * @return Collection<int, PenugasanMengajar>
     *
     * @throws ValidationException
     */
    private function simpan(array $data, array $baris, Closure $kunciGalat): Collection
    {
        $semester = $this->kunciSemesterTerbuka($data['semester_id'] ?? null);
        $rombel = $this->kunciRombel($semester, $data['rombel_id'] ?? null);

        /** @var list<array<string, mixed>> $baris */
        $baris = array_map(fn (mixed $satu): array => is_array($satu) ? $satu : [], $baris);
        $mapelId = $this->idDari($baris, 'mata_pelajaran_id');
        $ptkId = $this->idDari($baris, 'ptk_id');

        $mapel = MataPelajaran::query()->whereKey($mapelId)->orderBy('id')->sharedLock()->get()->keyBy('id');
        $ptk = Ptk::query()->whereKey($ptkId)->orderBy('id')->sharedLock()->get()->keyBy('id');
        $ptk->load('user');
        $sudahAda = PenugasanMengajar::query()
            ->where('semester_id', $semester->getKey())
            ->where('rombel_id', $rombel->getKey())
            ->whereIn('mata_pelajaran_id', $mapelId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'mata_pelajaran_id', 'ptk_id']);

        $galat = [];
        $dilihat = [];

        foreach ($baris as $indeks => $satu) {
            $satuMapel = is_numeric($satu['mata_pelajaran_id'] ?? null) ? $mapel->get((int) $satu['mata_pelajaran_id']) : null;
            $satuPtk = is_numeric($satu['ptk_id'] ?? null) ? $ptk->get((int) $satu['ptk_id']) : null;

            $galatMapel = $this->galatMapel($satuMapel);
            $galatPtk = $this->galatPtk($satuPtk);
            $galatJp = $this->galatJp($satu['jp'] ?? null);

            if ($galatMapel !== null) {
                $galat[$kunciGalat($indeks, 'mata_pelajaran_id')] = $galatMapel;
            }

            if ($galatJp !== null) {
                $galat[$kunciGalat($indeks, 'jp')] = $galatJp;
            }

            if ($galatPtk !== null) {
                $galat[$kunciGalat($indeks, 'ptk_id')] = $galatPtk;

                continue;
            }

            if ($satuMapel === null || $satuPtk === null) {
                continue;
            }

            $pasangan = "{$satuMapel->getKey()}-{$satuPtk->getKey()}";

            if (isset($dilihat[$pasangan])) {
                $galat[$kunciGalat($indeks, 'ptk_id')] = "{$satuPtk->nama_lengkap} sudah ada di baris ".($dilihat[$pasangan] + 1)." untuk {$satuMapel->kode}.";

                continue;
            }

            $dilihat[$pasangan] = $indeks;

            if ($sudahAda->contains(fn (PenugasanMengajar $ada): bool => $ada->mata_pelajaran_id === (int) $satuMapel->getKey() && $ada->ptk_id === (int) $satuPtk->getKey())) {
                $galat[$kunciGalat($indeks, 'ptk_id')] = "{$satuPtk->nama_lengkap} sudah ditugaskan mengajar {$satuMapel->kode} di {$rombel->nama} pada semester ini.";
            }
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }

        return new Collection(array_map(fn (array $satu): PenugasanMengajar => PenugasanMengajar::create([
            'semester_id' => (int) $semester->getKey(),
            'tahun_ajaran_id' => $semester->tahun_ajaran_id,
            'rombel_id' => (int) $rombel->getKey(),
            'mata_pelajaran_id' => (int) $satu['mata_pelajaran_id'],
            'ptk_id' => (int) $satu['ptk_id'],
            'jp' => (int) $satu['jp'],
        ]), $baris));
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
            throw ValidationException::withMessages(['semester_id' => 'Semester '.AktivitasAkademik::label($semester).' sudah lewat. Penugasan hanya bisa diubah untuk semester aktif atau sesudahnya.']);
        }

        return $semester;
    }

    /**
     * @throws ValidationException
     */
    private function kunciRombel(Semester $semester, mixed $rombelId): Rombel
    {
        $rombel = is_numeric($rombelId) ? Rombel::query()->whereKey((int) $rombelId)->sharedLock()->first() : null;

        if ($rombel === null) {
            throw ValidationException::withMessages(['rombel_id' => 'Pilih rombel.']);
        }

        if ($rombel->tahun_ajaran_id !== $semester->tahun_ajaran_id) {
            throw ValidationException::withMessages(['rombel_id' => 'Rombel '.AktivitasAkademik::label($rombel)." bukan dari tahun ajaran {$semester->tahunAjaran->nama}."]);
        }

        return $rombel;
    }

    /**
     * Locks the assignment and refuses it when its semester is no longer
     * open (an earlier semester), or there is no active semester at all.
     *
     * @throws PelanggaranAturanAkademik
     */
    private function kunciPenugasanTerbuka(PenugasanMengajar $penugasan): PenugasanMengajar
    {
        $terkunci = PenugasanMengajar::query()->whereKey($penugasan->getKey())->lockForUpdate()->firstOrFail();

        if ($this->periodeAkademik->semesterAktif() === null) {
            throw PelanggaranAturanAkademik::belumAdaSemesterAktif();
        }

        if (! $this->semesterTerbuka($terkunci->semester)) {
            throw PelanggaranAturanAkademik::semesterPenugasanSudahLewat(AktivitasAkademik::label($terkunci->semester));
        }

        return $terkunci;
    }

    private function galatMapel(?MataPelajaran $mapel): ?string
    {
        return match (true) {
            $mapel === null => 'Pilih mata pelajaran.',
            ! $mapel->status_aktif => "{$mapel->kode} {$mapel->nama} sedang tidak aktif.",
            $mapel->jenis === JenisMapel::Pilihan => "{$mapel->kode} {$mapel->nama} adalah mapel pilihan. Mapel pilihan diajarkan lewat Kelompok Mapel Pilihan, bukan per rombel.",
            default => null,
        };
    }

    private function galatPtk(?Ptk $ptk): ?string
    {
        return match (true) {
            $ptk === null => 'Pilih guru.',
            $ptk->jenis_ptk !== JenisPtk::Guru => "{$ptk->nama_lengkap} bukan guru, jadi tidak bisa ditugaskan mengajar.",
            $ptk->status !== StatusPtk::Aktif => "{$ptk->nama_lengkap} tidak aktif (status {$ptk->status->label()}), jadi tidak bisa ditugaskan mengajar.",
            default => null,
        };
    }

    private function galatJp(mixed $jp): ?string
    {
        $validator = Validator::make(['jp' => $jp], ['jp' => ['required', 'integer', 'between:1,60']], [], ['jp' => 'JP']);

        return $validator->fails() ? $validator->errors()->first('jp') : null;
    }

    /**
     * @param  list<array<string, mixed>>  $baris
     * @return list<int>
     */
    private function idDari(array $baris, string $kolom): array
    {
        $id = [];

        foreach ($baris as $satu) {
            if (is_numeric($satu[$kolom] ?? null)) {
                $id[] = (int) $satu[$kolom];
            }
        }

        $id = array_values(array_unique($id));
        sort($id);

        return $id;
    }
}
