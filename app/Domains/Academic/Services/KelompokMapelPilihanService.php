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
use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Attendance\Models\PertemuanKelas;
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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;
use Throwable;

/**
 * Satu-satunya tempat yang menulis kelompok mapel pilihan
 * (kelompok_mapel_pilihan) dan anggotanya.
 *
 * Aturan kelompok:
 * - hanya untuk semester aktif atau sesudahnya; kelompok semester sebelumnya
 *   hanya dibaca. Tanpa semester aktif tidak ada yang ditulis
 * - mapelnya aktif dan berjenis pilihan; tingkat milik jenjang sekolah;
 *   gurunya PTK aktif berjenis guru
 * - nama ("BIO 1") dirapikan (spasi di tepi dibuang, spasi di dalam
 *   diringkas), paling panjang 30 karakter, unik per semester dan mapel
 *   (pemeriksaan berkunci, dan indeks unik yang diubah menjadi galat isian)
 * - jp bilangan bulat 1 sampai 60; kapasitas kosong (tanpa batas) atau 1
 *   sampai 99, dan tidak pernah di bawah jumlah anggota aktif kelompok
 * - semester, tingkat, dan mapel tidak berubah sesudah dibuat; kelompok
 *   hanya dihapus selama belum punya anggota dan belum dipakai roster.
 *   Kelompok dibentuk lagi setiap semester: anggota tidak pernah disalin
 *
 * Aturan anggota:
 * - siswa aktif yang ditempatkan, di tahun ajaran semester itu, di rombel
 *   setingkat kelompok (dibaca lewat RombelSiswa)
 * - paling banyak satu kelompok per mapel per semester (pemeriksaan
 *   berkunci, dan indeks unik); mapel berapa pun
 * - kapasitas adalah batas keras, dihitung dengan baca berkunci yang
 *   menggabungkan siswa, hanya siswa aktif
 * - siswa yang pelajarannya bentrok dengan kelompok di roster yang berlaku
 *   atau terjadwal (JadwalPelajaran::entriBerlakuDanTerjadwal): pada jam
 *   kelompok itu rombelnya ada pelajaran, atau kelompok lain yang ia ikuti
 *   ada pelajaran. Ditolak di konfirmasi dengan satu baris per siswa ("Andi
 *   (X-A): Senin jam ke-2 bentrok dengan kelompok BIO 1"), sampai dikirim
 *   lagi dengan konfirmasi; peringatan yang dikonfirmasi ikut dicatat.
 *   Roster dan keanggotaan kelompok lain dibaca polos, tanpa kunci, karena
 *   ini peringatan, bukan aturan keras
 * - anggota yang keluar dari sekolah tetap tersimpan sebagai riwayat: hanya
 *   keanggotaan siswa aktif yang bisa dihapus. Setiap perubahan dicatat
 *   eksplisit dengan siswa sebagai subjek
 *
 * Kunci, dengan urutan ini: semester (baca), mapel (baca), guru (baca, kalau
 * dipilih), kelompok (tulis: semua kelompok mapel itu di semester itu saat
 * nama diperiksa, selain itu satu kelompok), siswa (baca), penempatan siswa
 * (baca), lalu anggota (hitungan berkunci, dan keanggotaan siswa untuk mapel
 * itu). Mapel dikunci sebelum kelompok karena baris anggota merujuknya dan
 * MataPelajaranService memegang mapel sambil menghitung kelompok; guru
 * sebelum kelompok karena PtkService memegang guru sambil menghitungnya.
 * Tanpa kunci identitas (KunciIdentitas): keanggotaan adalah data tentang
 * siswa di tabel lain, sama seperti presensi; penulisan data siswa sendiri
 * mengambil kunci identitas, baris siswa, dan penempatan, tidak pernah
 * kelompok, sehingga tidak ada putaran. Siswa yang barisnya sedang diubah
 * impor menunggu sampai impor selesai.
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
        private PenugasanGuru $penugasanGuru,
        private JadwalPelajaran $jadwalPelajaran,
    ) {}

    /**
     * Membuat kelompok. Nomornya nomor tertinggi semester, tingkat, dan
     * mapel itu ditambah satu, dibaca di bawah kunci kelompok semester dan
     * mapel tersebut; nomor dari $data diabaikan. Nomor tertinggi yang
     * pernah dihapus boleh dipakai lagi, karena kelompok hanya bisa dihapus
     * selama belum punya anggota dan belum dipakai roster.
     *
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
            $tingkat = Tingkat::from((int) $valid['tingkat']);
            $nomor = (int) KelompokMapelPilihan::query()
                ->where('semester_id', $semester->getKey())
                ->where('tingkat', $tingkat->value)
                ->where('mata_pelajaran_id', (int) $valid['mata_pelajaran_id'])
                ->max('nomor') + 1;

            return KelompokMapelPilihan::create([
                'semester_id' => (int) $semester->getKey(),
                'tingkat' => $tingkat,
                'mata_pelajaran_id' => (int) $valid['mata_pelajaran_id'],
                'nama' => $valid['nama'],
                'nomor' => $nomor,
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

            $jumlahJurnal = PertemuanKelas::query()->where('kelompok_mapel_pilihan_id', $terkunci->getKey())->sharedLock()->count();

            if ($jumlahJurnal > 0) {
                throw PelanggaranAturanAkademik::kelompokDipakaiJurnal($terkunci->nama, $jumlahJurnal);
            }

            $jumlahPenggantian = PenggantianGuru::query()->where('kelompok_mapel_pilihan_id', $terkunci->getKey())->sharedLock()->count();

            if ($jumlahPenggantian > 0) {
                throw PelanggaranAturanAkademik::kelompokDipakaiPenggantian($terkunci->nama, $jumlahPenggantian);
            }

            $terkunci->delete();
        });
    }

    /**
     * Menambah satu anggota. Siswa yang bentrok dengan kelompok di roster
     * ditolak di konfirmasi sampai $konfirmasi true.
     *
     * @throws PelanggaranAturanAkademik
     * @throws ValidationException konfirmasi, kalau bentrok belum dikonfirmasi
     */
    public function tambahAnggota(User $pelaku, KelompokMapelPilihan $kelompok, Siswa $siswa, bool $konfirmasi = false): AnggotaKelompokMapelPilihan
    {
        try {
            return DB::transaction(function () use ($pelaku, $kelompok, $siswa, $konfirmasi): AnggotaKelompokMapelPilihan {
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
                    throw PelanggaranAturanAkademik::siswaSudahDiKelompok($nama, $lain->kelompok->nama, $terkunci->mataPelajaran->nama);
                }

                $peringatan = self::bentrokRoster(
                    $terkunci,
                    $rombel,
                    $nama,
                    $this->jadwalPelajaran->entriBerlakuDanTerjadwal($terkunci->semester),
                    $this->penugasanGuru->idKelompokSiswa($siswaTerkunci),
                );

                if ($peringatan !== [] && ! $konfirmasi) {
                    throw ValidationException::withMessages(['konfirmasi' => $peringatan]);
                }

                $anggota = AnggotaKelompokMapelPilihan::create([
                    'kelompok_id' => (int) $terkunci->getKey(),
                    'semester_id' => $terkunci->semester_id,
                    'mata_pelajaran_id' => $terkunci->mata_pelajaran_id,
                    'siswa_id' => (int) $siswaTerkunci->getKey(),
                ]);

                $this->catat(AksiAkademik::SiswaMasukKelompokPilihan, $pelaku, $siswaTerkunci, $terkunci, $peringatan);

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
     * Menambah setiap siswa sendiri-sendiri, sehingga satu kegagalan tidak
     * membatalkan yang lain; alasannya dilaporkan per siswa, termasuk bentrok
     * roster yang belum dikonfirmasi ($konfirmasi berlaku untuk semua siswa
     * yang dikirim). Deadlock atau batas waktu kunci yang tetap terjadi
     * sesudah dicoba ulang dilaporkan untuk siswa itu ("coba lagi").
     *
     * @param  iterable<Siswa>  $siswa
     * @return array{berhasil: list<int>, gagal: array<int, string>}
     */
    public function tambahAnggotaBanyak(User $pelaku, KelompokMapelPilihan $kelompok, iterable $siswa, bool $konfirmasi = false): array
    {
        $berhasil = [];
        $gagal = [];

        foreach ($siswa as $satu) {
            try {
                $this->tambahAnggota($pelaku, $kelompok, $satu, $konfirmasi);
                $berhasil[] = (int) $satu->getKey();
            } catch (PelanggaranAturanAkademik $exception) {
                $gagal[(int) $satu->getKey()] = $exception->getMessage();
            } catch (ValidationException $exception) {
                $gagal[(int) $satu->getKey()] = implode(' ', $exception->errors()['konfirmasi'] ?? throw $exception);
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
     * Rombel untuk menyaring calon anggota $kelompok: rombel setingkat
     * kelompok di tahun ajaran semesternya, urut tampilan, sebagai
     * id => nama.
     *
     * @return array<int, string>
     */
    public function opsiRombel(KelompokMapelPilihan $kelompok): array
    {
        return Rombel::query()
            ->where('tahun_ajaran_id', $kelompok->semester->tahun_ajaran_id)
            ->where('tingkat', $kelompok->tingkat->value)
            ->urutanTampilan()
            ->get()
            ->mapWithKeys(fn (Rombel $rombel): array => [(int) $rombel->getKey() => $rombel->nama])
            ->all();
    }

    /**
     * Mata pelajaran yang boleh dibuat kelompoknya: aktif dan berjenis
     * pilihan, dalam urutan tampilan, sebagai id => "BIO Biologi".
     *
     * @return array<int, string>
     */
    public function opsiMapel(): array
    {
        return MataPelajaran::query()
            ->where('status_aktif', true)
            ->where('jenis', JenisMapel::Pilihan->value)
            ->urutanTampilan()
            ->get()
            ->mapWithKeys(fn (MataPelajaran $mapel): array => [(int) $mapel->getKey() => "{$mapel->kode} {$mapel->nama}"])
            ->all();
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
                    ! $mapel->status_aktif => "{$mapel->nama} sedang tidak aktif. Pilih mata pelajaran lain.",
                    $mapel->jenis !== JenisMapel::Pilihan => "{$mapel->nama} bukan mapel pilihan. Ubah jenisnya di menu Mata Pelajaran kalau memang mapel pilihan.",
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
                    $validator->errors()->add('nama', "Kelompok {$kembar->nama} sudah ada untuk {$mapel->nama} di semester ini.");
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

    /**
     * Peringatan bentrok roster untuk siswa yang akan ditambahkan, siswa_id
     * => satu baris, sama dengan yang ditolak tambahAnggota; untuk form
     * sebelum disimpan. Siswa tanpa rombel di tahun ajaran kelompok atau
     * tanpa bentrok tidak muncul. Baca polos, tanpa kunci, dengan jumlah
     * query tetap berapa pun banyak siswanya: roster dimuat sekali, lalu
     * siswa beserta rombelnya dan kelompok yang mereka ikuti dibaca
     * sekaligus. Kalau kelompok itu tidak ada di roster, tidak ada yang
     * dibaca lagi.
     *
     * @param  list<int>  $siswaId
     * @return array<int, string>
     */
    public function peringatanAnggota(KelompokMapelPilihan $kelompok, array $siswaId): array
    {
        if ($siswaId === []) {
            return [];
        }

        $entri = $this->jadwalPelajaran->entriBerlakuDanTerjadwal($kelompok->semester);

        if (! $entri->contains(fn (EntriRoster $satu): bool => $satu->kelompok_mapel_pilihan_id === (int) $kelompok->getKey())) {
            return [];
        }

        $tahunAjaranId = (int) $kelompok->semester->tahun_ajaran_id;
        $kelompokSiswa = $this->penugasanGuru->idKelompokPerSiswa($siswaId);
        $hasil = [];

        foreach ($this->rombelSiswa->denganRombelDi(Siswa::query()->with('user')->whereKey($siswaId)->orderBy('id'), $tahunAjaranId)->get() as $siswa) {
            $rombel = $this->rombelSiswa->rombelTermuatDi($siswa, $tahunAjaranId);
            $peringatan = $rombel === null ? [] : self::bentrokRoster($kelompok, $rombel, $siswa->user->name, $entri, $kelompokSiswa[(int) $siswa->getKey()] ?? []);

            if ($peringatan !== []) {
                $hasil[(int) $siswa->getKey()] = $peringatan[0];
            }
        }

        return $hasil;
    }

    /**
     * @param  list<string>  $peringatan  peringatan yang dikonfirmasi
     */
    private function catat(AksiAkademik $aksi, User $pelaku, Siswa $siswa, KelompokMapelPilihan $kelompok, array $peringatan = []): void
    {
        $logger = activity(AktivitasAkademik::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($siswa)
            ->event($aksi->value)
            ->withChanges(['attributes' => ['kelompok' => AktivitasAkademik::label($kelompok)]]);

        if ($peringatan !== []) {
            $logger->withProperty('peringatan', $peringatan);
        }

        $logger->log($aksi->label());
    }

    /**
     * Bentrok siswa dengan kelompok di roster yang berlaku atau terjadwal:
     * jam kelompok yang bersamaan dengan pelajaran rombelnya atau dengan
     * kelompok lain yang ia ikuti, dalam versi yang sama. Satu baris untuk
     * siswa itu, jam urut hari lalu jam ke-; pelajaran yang sama dari
     * beberapa versi atau beberapa guru (team teaching) disebut sekali.
     * Kosong kalau tidak bentrok. Tanpa query: $entri dari
     * JadwalPelajaran::entriBerlakuDanTerjadwal dan $idKelompokSiswa (kelompok
     * yang diikuti siswa itu) dimuat pemanggil.
     *
     * @param  EloquentCollection<int, EntriRoster>  $entri
     * @param  list<int>  $idKelompokSiswa
     * @return list<string>
     */
    private static function bentrokRoster(KelompokMapelPilihan $kelompok, Rombel $rombel, string $nama, EloquentCollection $entri, array $idKelompokSiswa): array
    {
        $idKelompok = (int) $kelompok->getKey();
        $jamKelompok = [];

        foreach ($entri as $satu) {
            if ($satu->kelompok_mapel_pilihan_id === $idKelompok) {
                $jamKelompok["{$satu->versi_roster_id}-{$satu->hari->value}-{$satu->jam_ke}"] = true;
            }
        }

        if ($jamKelompok === []) {
            return [];
        }

        $kelompokSiswa = array_flip($idKelompokSiswa);
        $bentrok = [];

        foreach ($entri as $satu) {
            if (! isset($jamKelompok["{$satu->versi_roster_id}-{$satu->hari->value}-{$satu->jam_ke}"]) || $satu->kelompok_mapel_pilihan_id === $idKelompok) {
                continue;
            }

            $kena = $satu->penugasanMengajar !== null
                ? $satu->penugasanMengajar->rombel_id === (int) $rombel->getKey()
                : isset($kelompokSiswa[(int) $satu->kelompok_mapel_pilihan_id]);

            if ($kena) {
                $kunci = sprintf('%d-%02d', $satu->hari->value, $satu->jam_ke);
                $bentrok[$kunci]['awalan'] = "{$satu->hari->label()} jam ke-{$satu->jam_ke}";
                $bentrok[$kunci]['label'][JadwalPelajaran::labelEntri($satu)] = true;
            }
        }

        if ($bentrok === []) {
            return [];
        }

        ksort($bentrok);

        return ["{$nama} ({$rombel->nama}): ".implode('; ', array_map(
            fn (array $satu): string => "{$satu['awalan']} bentrok dengan ".JadwalPelajaran::gabung(array_keys($satu['label'])),
            $bentrok,
        )).'.'];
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
