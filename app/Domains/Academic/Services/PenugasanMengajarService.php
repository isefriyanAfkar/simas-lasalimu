<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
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
use LogicException;

/**
 * Satu-satunya tempat yang menulis penugasan mengajar (penugasan_mengajar).
 *
 * Aturan:
 * - hanya untuk semester aktif atau sesudahnya; penugasan semester
 *   sebelumnya hanya dibaca. Tanpa semester aktif tidak ada yang ditulis
 * - rombelnya milik tahun ajaran semester itu (juga kunci asing pada kedua
 *   kolom); tahun_ajaran_id menyalinnya
 * - gurunya PTK berjenis guru yang berstatus aktif saat ditugaskan
 * - mapelnya aktif dan tidak berjenis pilihan. Mapel pilihan diajarkan
 *   kepada kelompok siswa yang memilihnya (KelompokMapelPilihan), tidak
 *   pernah per rombel, sehingga JP-nya tidak terhitung dua kali di beban
 *   mengajar. Sekolah dengan sistem paket (satu rombel mengambil mapel
 *   pilihan yang sama) memakai satu kelompok yang anggotanya semua siswa
 *   rombel itu
 * - jp (rencana jam per minggu) wajib, bilangan bulat 1 sampai 60
 * - satu rombel dan mapel boleh punya beberapa guru, masing-masing dengan
 *   jp-nya; satu semester, rombel, mapel, dan guru punya paling banyak satu
 *   penugasan aktif (belum berakhir) (pemeriksaan berkunci, dan indeks unik
 *   pada kolom generated yang diubah menjadi galat isian oleh
 *   KeunikanDatabase). Penugasan yang berakhir boleh berapa pun, sehingga
 *   guru yang berhenti lalu kembali menyimpan seluruh riwayatnya;
 *   kembalinya adalah penugasan baru
 * - penugasan yang berakhir tetap menyimpan jp-nya
 * - penugasan diakhiri dengan tanggal di dalam semesternya dan alasan
 *   (dicatat eksplisit); guru pengganti adalah penugasan baru
 * - penugasan yang dipakai roster yang berlaku atau terjadwal hanya
 *   diakhiri sesudah dikonfirmasi: peringatannya menyebut jumlah jam per
 *   versi, karena sesudah tanggal selesai jam itu dibaca sebagai penugasan
 *   pengganti kalau penggantinya tepat satu (JadwalPelajaran), selain itu
 *   tanpa guru. Peringatan yang dikonfirmasi ikut dicatat
 * - penugasan baru untuk rombel dan mapel yang penugasannya sudah berakhir
 *   dan dipakai roster yang berlaku atau terjadwal (calon pengganti) hanya
 *   disimpan sesudah dikonfirmasi kalau guru barunya sudah mengajar di jam
 *   yang dialihkan kepadanya: "Senin jam ke-1 (X-A Matematika): Darto sudah
 *   mengajar X-B Bahasa Inggris."
 * - penugasan hanya boleh dihapus selama belum dipakai (pemakaian(): jam di
 *   roster dan jurnal mengajar)
 *
 * Setiap penulisan mengunci dengan urutan ini: tahun ajaran (baca),
 * semester (baca), rombel (baca), mapel (baca, urut id), guru (baca, urut
 * id), lalu penugasan semester, rombel, dan mapel itu (tulis). Roster untuk
 * peringatan dibaca polos sesudahnya, tanpa kunci. Tanpa kunci identitas:
 * ini bukan data identitas. PtkService mengunci kunci akun lalu baris PTK
 * dan tidak pernah penugasan; RombelService::delete dan
 * MataPelajaranService mengunci barisnya sendiri lalu menghitung penugasan,
 * arah yang sama dengan di sini, sehingga tidak ada putaran.
 */
class PenugasanMengajarService
{
    /**
     * Two first saves into an empty range can deadlock on the gap lock; the
     * retry then sees the other row and fails validation.
     */
    private const int ATTEMPTS = 3;

    private const string PESAN_BARU_SAJA_DIBUAT = 'Penugasan ini baru saja dibuat pengguna lain. Periksa daftar, lalu simpan lagi.';

    public function __construct(private PeriodeAkademik $periodeAkademik, private JadwalPelajaran $jadwalPelajaran) {}

    /**
     * @param  array<string, mixed>  $data  semester_id, rombel_id, mata_pelajaran_id, ptk_id, jp, konfirmasi
     *
     * @throws ValidationException
     */
    public function tambah(User $pelaku, array $data): PenugasanMengajar
    {
        return KeunikanDatabase::jaga(['penugasan_mengajar_unik_aktif' => ['ptk_id', self::PESAN_BARU_SAJA_DIBUAT]], fn (): PenugasanMengajar => DB::transaction(
            fn (): PenugasanMengajar => $this->simpan($data, [$data], fn (int $indeks, string $field): string => $field)->sole(),
            self::ATTEMPTS,
        ));
    }

    /**
     * Beberapa mapel untuk satu rombel sekaligus, semua atau tidak sama
     * sekali. Galat sebuah baris dilaporkan di "baris.<indeks>.<field>";
     * peringatan guru pengganti untuk semua baris di konfirmasi.
     *
     * @param  array<string, mixed>  $data  semester_id, rombel_id, konfirmasi, baris: daftar {mata_pelajaran_id, ptk_id, jp}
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

        return KeunikanDatabase::jaga(['penugasan_mengajar_unik_aktif' => ['baris', self::PESAN_BARU_SAJA_DIBUAT]], fn (): Collection => DB::transaction(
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

            if ($terkunci->tanggal_selesai !== null) {
                throw PelanggaranAturanAkademik::jpPenugasanBerakhirTidakBerubah($terkunci->tanggal_selesai->toDateString());
            }

            $galat = $this->galatJp($jp);

            if ($galat !== null) {
                throw ValidationException::withMessages(['jp' => $galat]);
            }

            $terkunci->update(['jp' => (int) $jp]);

            return $penugasan->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data  tanggal_selesai (Y-m-d), catatan_selesai, konfirmasi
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

            $peringatan = $this->peringatanAkhiri($terkunci);

            if ($peringatan !== [] && ! filter_var($data['konfirmasi'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw ValidationException::withMessages(['konfirmasi' => $peringatan]);
            }

            $terkunci->update($valid);

            $logger = activity(AktivitasAkademik::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event(AksiAkademik::PenugasanMengajarDiakhiri->value)
                ->withChanges(['attributes' => $valid]);

            if ($peringatan !== []) {
                $logger->withProperty('peringatan', $peringatan);
            }

            $logger->log(AksiAkademik::PenugasanMengajarDiakhiri->label());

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
     * What "Salin dari semester sebelumnya" would do for $tujuan, before
     * anything is saved. The source is the semester that starts just before
     * $tujuan; only its running assignments (not ended) are taken. Each one
     * goes to the rombel of the same name (tingkat and penanda) in the
     * target's school year: the same rombel from Ganjil to Genap, the new
     * X-A in a new school year. Every item has a label such as
     * "X-A Matematika: Hafida (4 JP)". sidik identifies the list to copy;
     * salin() refuses when the list changed since.
     *
     * @return array{sumber: string|null, disalin: list<array{label: string, rombel_id: int, mata_pelajaran_id: int, ptk_id: int, jp: int}>, sudah_ada: list<array{label: string}>, rombel_tidak_ada: list<array{label: string}>, guru_tidak_aktif: list<array{label: string}>, mapel_tidak_aktif: list<array{label: string}>, sidik: string}
     *
     * @throws PelanggaranAturanAkademik when $tujuan is an earlier semester or none is active
     */
    public function pratinjauSalin(Semester $tujuan): array
    {
        return $this->hitungSalin($tujuan, false);
    }

    /**
     * Copies what pratinjauSalin() listed, all or nothing, and logs it with
     * the number copied. A deadlock (two copies into the same empty
     * semester) is retried; the retry works everything out again and then
     * refuses cleanly because the list changed. Everything is worked out again under locks; when
     * the result differs from the summary the operator saw ($sidik), nothing
     * is copied.
     *
     * @return int the number of assignments copied
     *
     * @throws PelanggaranAturanAkademik
     */
    public function salin(User $pelaku, Semester $tujuan, string $sidik): int
    {
        return DB::transaction(function () use ($pelaku, $tujuan, $sidik): int {
            $hasil = $this->hitungSalin($tujuan, true);

            if (! hash_equals($hasil['sidik'], $sidik)) {
                throw PelanggaranAturanAkademik::salinPenugasanBerubah();
            }

            if ($hasil['disalin'] === []) {
                throw PelanggaranAturanAkademik::tidakAdaPenugasanUntukDisalin(AktivitasAkademik::label($tujuan));
            }

            foreach ($hasil['disalin'] as $satu) {
                PenugasanMengajar::create([
                    'semester_id' => (int) $tujuan->getKey(),
                    'tahun_ajaran_id' => $tujuan->tahun_ajaran_id,
                    'rombel_id' => $satu['rombel_id'],
                    'mata_pelajaran_id' => $satu['mata_pelajaran_id'],
                    'ptk_id' => $satu['ptk_id'],
                    'jp' => $satu['jp'],
                ]);
            }

            activity(AktivitasAkademik::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($tujuan)
                ->event(AksiAkademik::PenugasanMengajarDisalin->value)
                ->withChanges(['attributes' => ['dari' => (string) $hasil['sumber'], 'ke' => AktivitasAkademik::label($tujuan), 'jumlah' => count($hasil['disalin'])]])
                ->log(AksiAkademik::PenugasanMengajarDisalin->label());

            return count($hasil['disalin']);
        }, self::ATTEMPTS);
    }

    /**
     * Rombel yang boleh dipilih untuk penugasan di semester $semesterId:
     * rombel tahun ajaran semester itu, urut tampilan, sebagai id => nama.
     * Kosong kalau semester tidak ada.
     *
     * @return array<int, string>
     */
    public function opsiRombel(mixed $semesterId): array
    {
        $semester = is_numeric($semesterId) ? Semester::query()->find((int) $semesterId) : null;

        if ($semester === null) {
            return [];
        }

        return Rombel::query()
            ->where('tahun_ajaran_id', $semester->tahun_ajaran_id)
            ->urutanTampilan()
            ->get()
            ->mapWithKeys(fn (Rombel $rombel): array => [(int) $rombel->getKey() => $rombel->nama])
            ->all();
    }

    /**
     * Mata pelajaran yang boleh ditugaskan per rombel: aktif dan bukan mapel
     * pilihan, dalam urutan tampilan, sebagai id => "MTK Matematika".
     *
     * @return array<int, string>
     */
    public function opsiMapel(): array
    {
        return MataPelajaran::query()
            ->where('status_aktif', true)
            ->where('jenis', '!=', JenisMapel::Pilihan->value)
            ->urutanTampilan()
            ->get()
            ->mapWithKeys(fn (MataPelajaran $mapel): array => [(int) $mapel->getKey() => "{$mapel->kode} {$mapel->nama}"])
            ->all();
    }

    /**
     * Guru yang boleh ditugaskan mengajar (juga dalam kelompok mapel
     * pilihan) dan menjadi wali kelas: berjenis guru dan aktif, urut nama,
     * sebagai id => nama lengkap bergelar.
     *
     * @return array<int, string>
     */
    public function opsiGuru(): array
    {
        return Ptk::query()
            ->with('user')
            ->where('jenis_ptk', JenisPtk::Guru->value)
            ->where('status', StatusPtk::Aktif->value)
            ->get()
            ->sortBy(fn (Ptk $ptk): string => $ptk->user->name)
            ->mapWithKeys(fn (Ptk $ptk): array => [(int) $ptk->getKey() => $ptk->nama_lengkap])
            ->all();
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
        return self::terbukaTerhadap($semester, $this->periodeAkademik->semesterAktif());
    }

    /**
     * The same test against an active semester already read, for lists that
     * check many rows.
     */
    public static function terbukaTerhadap(Semester $semester, ?Semester $aktif): bool
    {
        return $aktif !== null && $semester->tanggal_mulai->gte($aktif->tanggal_mulai);
    }

    /**
     * For lists: a check of semesterTerbuka() that reads the active semester
     * once, on the first row, however many rows it is asked about.
     *
     * @return Closure(Semester): bool
     */
    public function pemeriksaSemesterTerbuka(): Closure
    {
        $aktif = null;
        $dibaca = false;

        return function (Semester $semester) use (&$aktif, &$dibaca): bool {
            if (! $dibaca) {
                $aktif = $this->periodeAkademik->semesterAktif();
                $dibaca = true;
            }

            return self::terbukaTerhadap($semester, $aktif);
        };
    }

    /**
     * With $kunci (inside salin()'s transaction) the rows are read under the
     * usual lock order: the target semester (shared), its school year's
     * rombel (shared), the subjects and teachers (shared, by id), then the
     * target semester's assignments (for update).
     *
     * @return array{sumber: string|null, disalin: list<array{label: string, rombel_id: int, mata_pelajaran_id: int, ptk_id: int, jp: int}>, sudah_ada: list<array{label: string}>, rombel_tidak_ada: list<array{label: string}>, guru_tidak_aktif: list<array{label: string}>, mapel_tidak_aktif: list<array{label: string}>, sidik: string}
     *
     * @throws PelanggaranAturanAkademik
     */
    private function hitungSalin(Semester $tujuan, bool $kunci): array
    {
        if ($this->periodeAkademik->semesterAktif() === null) {
            throw PelanggaranAturanAkademik::belumAdaSemesterAktif();
        }

        if ($kunci) {
            $tujuan = $this->kunciSemester((int) $tujuan->getKey()) ?? throw new LogicException('Semester tujuan tidak ada.');
        }

        if (! $this->semesterTerbuka($tujuan)) {
            throw PelanggaranAturanAkademik::semesterPenugasanSudahLewat(AktivitasAkademik::label($tujuan));
        }

        $hasil = ['sumber' => null, 'disalin' => [], 'sudah_ada' => [], 'rombel_tidak_ada' => [], 'guru_tidak_aktif' => [], 'mapel_tidak_aktif' => []];
        $sumber = Semester::query()->where('tanggal_mulai', '<', $tujuan->tanggal_mulai->toDateString())->orderByDesc('tanggal_mulai')->first();

        if ($sumber === null) {
            return [...$hasil, 'sidik' => self::sidik([])];
        }

        $hasil['sumber'] = AktivitasAkademik::label($sumber);
        $asal = PenugasanMengajar::query()
            ->with(['rombel', 'mataPelajaran', 'ptk.user'])
            ->where('semester_id', $sumber->getKey())
            ->whereNull('tanggal_selesai')
            ->orderBy('id')
            ->get();

        $rombel = Rombel::query()->where('tahun_ajaran_id', $tujuan->tahun_ajaran_id)->orderBy('id')
            ->when($kunci, fn ($query) => $query->sharedLock())->get()
            ->keyBy(fn (Rombel $satu): string => "{$satu->tingkat->value}-{$satu->penanda}");
        $mapel = MataPelajaran::query()->whereKey($asal->pluck('mata_pelajaran_id')->unique()->all())->orderBy('id')
            ->when($kunci, fn ($query) => $query->sharedLock())->get()->keyBy('id');
        $ptk = Ptk::query()->whereKey($asal->pluck('ptk_id')->unique()->all())->orderBy('id')
            ->when($kunci, fn ($query) => $query->sharedLock())->get()->keyBy('id');
        $sudahAda = PenugasanMengajar::query()->where('semester_id', $tujuan->getKey())->whereNull('tanggal_selesai')->orderBy('id')
            ->when($kunci, fn ($query) => $query->lockForUpdate())->get(['id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id'])
            ->mapWithKeys(fn (PenugasanMengajar $satu): array => ["{$satu->rombel_id}-{$satu->mata_pelajaran_id}-{$satu->ptk_id}" => true]);

        foreach ($asal as $penugasan) {
            $label = "{$penugasan->rombel->nama} {$penugasan->mataPelajaran->nama}: {$penugasan->ptk->nama_lengkap} ({$penugasan->jp} JP)";
            $target = $rombel->get("{$penugasan->rombel->tingkat->value}-{$penugasan->rombel->penanda}");
            $satuMapel = $mapel->get($penugasan->mata_pelajaran_id);
            $satuPtk = $ptk->get($penugasan->ptk_id);

            if ($target === null) {
                $hasil['rombel_tidak_ada'][] = ['label' => $label];
            } elseif ($this->galatPtk($satuPtk) !== null) {
                $hasil['guru_tidak_aktif'][] = ['label' => $label];
            } elseif ($this->galatMapel($satuMapel) !== null) {
                $hasil['mapel_tidak_aktif'][] = ['label' => $label];
            } elseif (isset($sudahAda["{$target->getKey()}-{$penugasan->mata_pelajaran_id}-{$penugasan->ptk_id}"])) {
                $hasil['sudah_ada'][] = ['label' => $label];
            } else {
                $hasil['disalin'][] = [
                    'label' => $label,
                    'rombel_id' => (int) $target->getKey(),
                    'mata_pelajaran_id' => $penugasan->mata_pelajaran_id,
                    'ptk_id' => $penugasan->ptk_id,
                    'jp' => $penugasan->jp,
                ];
            }
        }

        return [...$hasil, 'sidik' => self::sidik($hasil['disalin'])];
    }

    /**
     * @param  list<array{label: string, rombel_id: int, mata_pelajaran_id: int, ptk_id: int, jp: int}>  $disalin
     */
    private static function sidik(array $disalin): string
    {
        return hash('sha256', (string) json_encode(array_map(fn (array $satu): array => [$satu['rombel_id'], $satu['mata_pelajaran_id'], $satu['ptk_id'], $satu['jp']], $disalin)));
    }

    /**
     * For PtkService, inside its transaction after it locked the PTK row:
     * what a teacher still teaches, counted with locking reads. Running
     * assignments and groups count only in the active semester or later;
     * a homeroom role counts while it is active. A teacher with any of
     * these stays a guru.
     *
     * @return array{penugasan: int, kelompok: int, wali: int}
     */
    public function tugasTerbukaTerkunci(Ptk $ptk): array
    {
        $aktif = $this->periodeAkademik->semesterAktif();
        $semesterTerbuka = Semester::query()->select('id')->whereDate('tanggal_mulai', '>=', $aktif?->tanggal_mulai->toDateString() ?? '9999-12-31');

        return [
            'penugasan' => PenugasanMengajar::query()->where('ptk_id', $ptk->getKey())->whereIn('semester_id', $semesterTerbuka)->berjalan()->sharedLock()->count(),
            'kelompok' => KelompokMapelPilihan::query()->where('ptk_id', $ptk->getKey())->whereIn('semester_id', $semesterTerbuka)->sharedLock()->count(),
            'wali' => WaliKelas::query()->where('ptk_id', $ptk->getKey())->whereNull('tanggal_selesai')->sharedLock()->count(),
        ];
    }

    /**
     * Apa saja yang memakai sebuah penugasan, sebagai label => jumlah,
     * dihitung dengan baca berkunci sesudah penugasannya dikunci: jam di
     * roster (versi apa pun, draf atau terbit) dan jurnal mengajar yang diisi
     * lewat penugasan itu.
     *
     * @return array<string, int>
     */
    private function pemakaian(PenugasanMengajar $penugasan): array
    {
        return [
            'jam di roster' => EntriRoster::query()->where('penugasan_mengajar_id', $penugasan->getKey())->sharedLock()->count(),
            'jurnal mengajar' => PertemuanKelas::query()->where('penugasan_mengajar_id', $penugasan->getKey())->sharedLock()->count(),
        ];
    }

    /**
     * Peringatan guru pengganti untuk form tambah, sama dengan yang ditolak
     * tambah dan tambahBanyak, sebelum disimpan. Kosong selama semester,
     * rombel, atau barisnya belum lengkap. Baca polos, tanpa kunci.
     *
     * @param  array<string, mixed>  $data  semester_id, rombel_id, baris: daftar {mata_pelajaran_id, ptk_id}
     * @return list<string>
     */
    public function peringatanTambah(array $data): array
    {
        $semester = is_numeric($data['semester_id'] ?? null) ? Semester::query()->find((int) $data['semester_id']) : null;
        $rombel = is_numeric($data['rombel_id'] ?? null) ? Rombel::query()->find((int) $data['rombel_id']) : null;
        $baris = is_array($data['baris'] ?? null) ? array_values(array_filter($data['baris'], 'is_array')) : [];

        if ($semester === null || $rombel === null || $baris === []) {
            return [];
        }

        $mapel = MataPelajaran::query()->whereKey($this->idDari($baris, 'mata_pelajaran_id'))->get()->keyBy('id');
        $ptk = Ptk::query()->with('user')->whereKey($this->idDari($baris, 'ptk_id'))->get()->keyBy('id');

        return $this->peringatanPengganti($semester, $rombel, array_map(fn (array $satu): array => [
            is_numeric($satu['mata_pelajaran_id'] ?? null) ? $mapel->get((int) $satu['mata_pelajaran_id']) : null,
            is_numeric($satu['ptk_id'] ?? null) ? $ptk->get((int) $satu['ptk_id']) : null,
        ], $baris));
    }

    /**
     * Peringatan untuk akhiri, juga untuk form sebelum disimpan: jumlah jam
     * per versi roster yang berlaku atau terjadwal yang memakai penugasan
     * ini, dalam satu baris. Kosong kalau tidak dipakai. Baca polos.
     *
     * @return list<string>
     */
    public function peringatanAkhiri(PenugasanMengajar $penugasan): array
    {
        $perVersi = [];

        foreach ($this->jadwalPelajaran->entriBerlakuDanTerjadwal($penugasan->semester) as $satu) {
            if ($satu->penugasan_mengajar_id === (int) $penugasan->getKey()) {
                $tanggal = (string) $satu->versiRoster->berlaku_mulai?->toDateString();
                $perVersi[$tanggal] = ($perVersi[$tanggal] ?? 0) + 1;
            }
        }

        if ($perVersi === []) {
            return [];
        }

        ksort($perVersi);
        $bagian = array_map(fn (string $tanggal, int $jumlah): string => "roster mulai {$tanggal} ({$jumlah} jam)", array_keys($perVersi), $perVersi);

        return ['Penugasan ini dipakai '.JadwalPelajaran::gabung($bagian).'. Sesudah tanggal selesai, jam itu diajar penugasan pengganti kalau penggantinya tepat satu; selain itu tampil tanpa guru.'];
    }

    /**
     * Peringatan untuk penugasan baru yang menjadi calon pengganti: jam di
     * roster yang berlaku atau terjadwal yang dipegang penugasan rombel dan
     * mapel yang sama yang sudah berakhir (jam yang dialihkan), tempat guru
     * barunya sudah mengajar pelajaran lain dalam versi yang sama. Satu baris
     * per jam, urut hari lalu jam ke-; pelajaran yang sama dari beberapa versi
     * disebut sekali.
     *
     * @param  list<array{MataPelajaran|null, Ptk|null}>  $baris
     * @return list<string>
     */
    private function peringatanPengganti(Semester $semester, Rombel $rombel, array $baris): array
    {
        $entri = $this->jadwalPelajaran->entriBerlakuDanTerjadwal($semester);

        if ($entri->isEmpty()) {
            return [];
        }

        $peringatan = [];

        foreach ($baris as [$mapel, $ptk]) {
            if ($mapel === null || $ptk === null) {
                continue;
            }

            $samaPelajaran = fn (?PenugasanMengajar $satu): bool => $satu !== null && $satu->rombel_id === (int) $rombel->getKey() && $satu->mata_pelajaran_id === (int) $mapel->getKey();
            $dialihkan = [];

            foreach ($entri as $satu) {
                if ($samaPelajaran($satu->penugasanMengajar) && $satu->penugasanMengajar?->tanggal_selesai !== null) {
                    $dialihkan["{$satu->versi_roster_id}-{$satu->hari->value}-{$satu->jam_ke}"] = $satu;
                }
            }

            $bentrok = [];

            foreach ($entri as $satu) {
                $asal = $dialihkan["{$satu->versi_roster_id}-{$satu->hari->value}-{$satu->jam_ke}"] ?? null;
                $sumber = $satu->penugasanMengajar ?? $satu->kelompokMapelPilihan;

                if ($asal === null || $sumber === null || (int) $sumber->ptk_id !== (int) $ptk->getKey() || $samaPelajaran($satu->penugasanMengajar)) {
                    continue;
                }

                $kunci = sprintf('%d-%02d', $satu->hari->value, $satu->jam_ke);
                $bentrok[$kunci]['awalan'] = "{$satu->hari->label()} jam ke-{$satu->jam_ke} (".JadwalPelajaran::labelEntri($asal).')';
                $bentrok[$kunci]['label'][JadwalPelajaran::labelEntri($satu)] = true;
            }

            ksort($bentrok);

            foreach ($bentrok as $satu) {
                $peringatan[] = "{$satu['awalan']}: {$ptk->nama_lengkap} sudah mengajar ".JadwalPelajaran::gabung(array_keys($satu['label'])).'.';
            }
        }

        return $peringatan;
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
            ->whereNull('tanggal_selesai')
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
                $galat[$kunciGalat($indeks, 'ptk_id')] = "{$satuPtk->nama_lengkap} sudah ada di baris ".($dilihat[$pasangan] + 1)." untuk {$satuMapel->nama}.";

                continue;
            }

            $dilihat[$pasangan] = $indeks;

            if ($sudahAda->contains(fn (PenugasanMengajar $ada): bool => $ada->mata_pelajaran_id === (int) $satuMapel->getKey() && $ada->ptk_id === (int) $satuPtk->getKey())) {
                $galat[$kunciGalat($indeks, 'ptk_id')] = "{$satuPtk->nama_lengkap} sudah ditugaskan mengajar {$satuMapel->nama} di {$rombel->nama} pada semester ini.";
            }
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }

        $peringatan = $this->peringatanPengganti($semester, $rombel, array_map(fn (array $satu): array => [$mapel->get((int) $satu['mata_pelajaran_id']), $ptk->get((int) $satu['ptk_id'])], $baris));

        if ($peringatan !== [] && ! filter_var($data['konfirmasi'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw ValidationException::withMessages(['konfirmasi' => $peringatan]);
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
     * The semester's school year (shared), then the semester (shared): the
     * assignment row refers to both, and a write that holds the school year
     * (activation, semester dates) then writes semesters, so the school year
     * always comes first.
     */
    private function kunciSemester(int $semesterId): ?Semester
    {
        $tahunAjaranId = Semester::query()->whereKey($semesterId)->value('tahun_ajaran_id');

        if ($tahunAjaranId === null) {
            return null;
        }

        TahunAjaran::query()->whereKey($tahunAjaranId)->sharedLock()->first(['id']);

        return Semester::query()->whereKey($semesterId)->sharedLock()->first();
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

        $semester = is_numeric($semesterId) ? $this->kunciSemester((int) $semesterId) : null;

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
            ! $mapel->status_aktif => "{$mapel->nama} sedang tidak aktif.",
            $mapel->jenis === JenisMapel::Pilihan => "{$mapel->nama} adalah mapel pilihan. Mapel pilihan diajarkan lewat Kelompok Mapel Pilihan, bukan per rombel.",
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
