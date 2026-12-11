<?php

namespace App\Domains\People\Services;

use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Foundation\Enums\JenisKunciIdentitas;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\KunciIdentitas;
use App\Domains\Foundation\Services\PelanggaranAturanPengguna;
use App\Domains\Foundation\Services\UserService;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Enums\AksiKepegawaian;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\StatusKepegawaian;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;
use Spatie\Activitylog\Support\CauserResolver;

/**
 * Satu-satunya tempat yang menulis data guru dan staf (PTK). Satu form
 * memuat akun, biodata, dan isian kepegawaian; create() dan update()
 * menyimpan ketiganya dalam satu transaksi dan melaporkan galat ketiganya
 * sekaligus.
 *
 * Akun dan biodata mengikuti UserService (validasiAkunPtk, simpanAkunPtk):
 * aturan nama, username, email, dan biodata yang sama, termasuk
 * perlindungan NIK, dengan jenis_kelamin wajib.
 * - akun "baru" membuat akun aktif tanpa peran panel, dengan kata sandi
 *   acak yang tidak pernah ditampilkan
 * - akun "ada" menghubungkan akun yang belum punya data guru/staf, bukan
 *   akun siswa, wali murid, atau perangkat presensi, dan boleh dikelola
 *   pelaku menurut UserService::canManageAccount: hanya super admin yang
 *   menghubungkan akun super admin atau operator, termasuk akun operator
 *   itu sendiri. Peran panel akun itu tetap.
 * - akun mendapat peran staf sesuai jenis_ptk (guru atau tendik); mengubah
 *   jenis_ptk menukar peran itu; peran lain tidak pernah dicabut
 *
 * Isian kepegawaian:
 * - nip 18 digit dan nuptk 16 digit, unik kalau diisi
 * - kode dirapikan dan dijadikan huruf besar, 1 sampai 10 huruf dan angka,
 *   unik kalau diisi; pesan "sudah dipakai" menyebut nama lengkap pemiliknya
 * - gelar_depan (maks. 50) dan gelar_belakang (maks. 100) boleh kosong,
 *   spasi di dalamnya dirapatkan
 * - status_kepegawaian_id harus aktif, kecuali status yang sudah dipegang
 * - tahun_sertifikasi 4 digit, tidak sesudah tahun ini, dan hanya diisi
 *   kalau sertifikasi bernilai true
 *
 * Status: guru/staf baru berstatus aktif; create() dan update() tidak
 * pernah mengubah status. ubahStatus() memindah aktif ke mutasi, pensiun,
 * atau berhenti dengan tanggal (tidak sesudah hari ini) dan keterangan,
 * menonaktifkan akunnya kecuali akun itu punya peran panel, dan melepas
 * semua kartu presensi aktifnya lewat kontrak PelepasanKartu (diisi
 * Attendance) di transaksi yang sama.
 * aktifkanKembali() menghapus status keluar dan mengaktifkan akun lagi hanya
 * kalau akun itu masih nonaktif karena perubahan status tadi; kartu yang
 * sudah dilepas tidak dipulihkan. Keduanya
 * dicatat eksplisit (log "kepegawaian"). Guru/staf tidak pernah dihapus.
 *
 * Pelaku hanya boleh mengubah data atau status guru/staf kalau
 * UserService::canManage membolehkannya mengelola akun guru/staf itu.
 */
class PtkService
{
    public const string PESAN_AKUN_SISWA = 'Pengguna ini akun siswa dan tidak bisa dihubungkan sebagai guru/staf.';

    public const string PESAN_AKUN_WALI = 'Pengguna ini akun wali murid dan tidak bisa dihubungkan sebagai guru/staf.';

    public const string PESAN_AKUN_PERANGKAT = 'Pengguna ini akun perangkat presensi dan tidak bisa dihubungkan sebagai guru/staf.';

    private const int ATTEMPTS = 3;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'ptk_nip_unique' => ['nip', 'NIP ini baru saja dipakai guru/staf lain. Periksa lagi, lalu simpan.'],
        'ptk_nuptk_unique' => ['nuptk', 'NUPTK ini baru saja dipakai guru/staf lain. Periksa lagi, lalu simpan.'],
        'ptk_kode_unique' => ['kode', 'Kode ini baru saja dipakai guru/staf lain. Periksa lagi, lalu simpan.'],
        'ptk_user_id_unique' => ['user_id', 'Pengguna ini baru saja didaftarkan sebagai guru/staf. Periksa daftar, lalu simpan lagi.'],
    ];

    /**
     * @var array<string, string>
     */
    private const array LABEL_UNIK = [
        'nip' => 'NIP',
        'nuptk' => 'NUPTK',
        'kode' => 'Kode',
    ];

    public function __construct(
        private UserService $userService,
        private PenugasanMengajarService $penugasanMengajar,
        private WaktuSekolah $waktuSekolah,
        private PelepasanKartu $pelepasanKartu,
    ) {}

    /**
     * @param  array<string, mixed>  $data  akun ("baru" or "ada"), user_id, the account and biodata fields, and the staff fields
     *
     * @throws ValidationException
     */
    public function create(User $pelaku, array $data): Ptk
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): Ptk => DB::transaction(function () use ($pelaku, $data): Ptk {
            $this->lockStaffRows();

            $galat = [];
            $akun = null;
            $mode = $data['akun'] ?? null;

            if (! in_array($mode, ['baru', 'ada'], true)) {
                $galat['akun'] = ['Pilih akun baru atau pengguna yang sudah ada.'];
            }

            if ($mode === 'ada') {
                [$akun, $pesan] = $this->accountToLink($pelaku, $data['user_id'] ?? null);

                if ($pesan !== null) {
                    $galat['user_id'] = [$pesan];
                }
            }

            if ($mode !== 'ada' || $akun !== null) {
                $galat = [...$galat, ...self::errorsOf(fn () => $this->userService->validasiAkunPtk($data, $akun))];
            }

            $ptkData = null;
            $galat = [...$galat, ...self::errorsOf(function () use ($data, &$ptkData): void {
                $ptkData = $this->validateStaffFields($data, null);
            })];

            if ($galat !== [] || $ptkData === null) {
                throw ValidationException::withMessages($galat);
            }

            $jenis = JenisPtk::from($ptkData['jenis_ptk']);
            $user = $this->userService->simpanAkunPtk($pelaku, $akun, $data, $jenis->peran());

            return app(CauserResolver::class)->withCauser($pelaku, fn (): Ptk => Ptk::create([
                ...$ptkData,
                'user_id' => $user->getKey(),
                'status' => StatusPtk::Aktif,
            ]));
        }, self::ATTEMPTS));
    }

    /**
     * The status and the exit fields are not taken from $data.
     *
     * @param  array<string, mixed>  $data  the account and biodata fields (with hapus_nik) and the staff fields
     *
     * @throws ValidationException
     */
    public function update(User $pelaku, Ptk $ptk, array $data): Ptk
    {
        $this->ensureCanManage($pelaku, $ptk);

        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): Ptk => DB::transaction(function () use ($pelaku, $ptk, $data): Ptk {
            $this->lockStaffRows();
            $ptk->refresh();

            $galat = self::errorsOf(fn () => $this->userService->validasiAkunPtk($data, $ptk->user));

            $ptkData = null;
            $galat = [...$galat, ...self::errorsOf(function () use ($data, $ptk, &$ptkData): void {
                $ptkData = $this->validateStaffFields($data, $ptk);
            })];

            if ($galat !== [] || $ptkData === null) {
                throw ValidationException::withMessages($galat);
            }

            $jenis = JenisPtk::from($ptkData['jenis_ptk']);

            if ($ptk->jenis_ptk === JenisPtk::Guru && $jenis !== JenisPtk::Guru) {
                $this->pastikanTidakMengajarLagi($ptk);
            }

            $this->userService->simpanAkunPtk($pelaku, $ptk->user, $data, $jenis->peran());

            app(CauserResolver::class)->withCauser($pelaku, fn (): bool => $ptk->update($ptkData));

            return $ptk;
        }, self::ATTEMPTS));
    }

    /**
     * Guru/staf keluar dengan status mutasi, pensiun, atau berhenti. Di dalam
     * satu transaksi: baris PTK dikunci, status dan akun diubah, lalu semua
     * kartu presensi aktifnya dilepas (baris kartu dikunci paling akhir,
     * sesudah baris PTK). Galat validasi atau pembatalan transaksi membatalkan
     * semuanya, termasuk pelepasan kartu.
     *
     * @param  array{status?: mixed, tanggal_keluar?: mixed, keterangan_keluar?: mixed}  $data
     *
     * @throws ValidationException
     */
    public function ubahStatus(User $pelaku, Ptk $ptk, array $data): Ptk
    {
        $this->ensureCanManage($pelaku, $ptk);

        return DB::transaction(function () use ($pelaku, $ptk, $data): Ptk {
            $terkunci = $this->lockStaffRow($ptk);

            if ($terkunci->status !== StatusPtk::Aktif) {
                throw PelanggaranAturanKepegawaian::sudahTidakAktif();
            }

            if (is_string($data['keterangan_keluar'] ?? null)) {
                $data['keterangan_keluar'] = self::normalizeSpaces($data['keterangan_keluar']);
            }

            /** @var array{status: string, tanggal_keluar: string, keterangan_keluar: string} $validated */
            $validated = Validator::make($data, [
                'status' => ['required', 'string', Rule::in(array_keys(StatusPtk::opsiKeluar()))],
                'tanggal_keluar' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->waktuSekolah->hariIni()],
                'keterangan_keluar' => ['required', 'string', 'max:500'],
            ], [
                'tanggal_keluar.before_or_equal' => 'Tanggal keluar tidak boleh setelah hari ini.',
            ], [
                'status' => 'status',
                'tanggal_keluar' => 'tanggal keluar',
                'keterangan_keluar' => 'keterangan',
            ])->validate();

            $statusBaru = StatusPtk::from($validated['status']);

            $terkunci->update([
                'status' => $statusBaru,
                'tanggal_keluar' => $validated['tanggal_keluar'],
                'keterangan_keluar' => $validated['keterangan_keluar'],
                'log_penonaktifan_akun_id' => $this->userService->nonaktifkanKarenaStatusKeluar($pelaku, $terkunci->user),
            ]);

            $this->pelepasanKartu->lepasKartuPtk($pelaku, $terkunci, $statusBaru);

            $this->log(AksiKepegawaian::PtkStatusDiubah, $pelaku, $terkunci, [
                'attributes' => [
                    'status' => $validated['status'],
                    'tanggal_keluar' => $validated['tanggal_keluar'],
                    'keterangan_keluar' => $validated['keterangan_keluar'],
                ],
                'old' => ['status' => StatusPtk::Aktif->value],
            ]);

            return $ptk->refresh();
        });
    }

    /**
     * Come back to aktif. The account is reactivated only when it is still
     * inactive because of the deactivation done by ubahStatus(); see
     * UserService::aktifkanKembaliSetelahStatusKeluar().
     */
    public function aktifkanKembali(User $pelaku, Ptk $ptk): Ptk
    {
        $this->ensureCanManage($pelaku, $ptk);

        return DB::transaction(function () use ($pelaku, $ptk): Ptk {
            $terkunci = $this->lockStaffRow($ptk);

            if ($terkunci->status === StatusPtk::Aktif) {
                throw PelanggaranAturanKepegawaian::sudahAktif();
            }

            $lama = [
                'status' => $terkunci->status->value,
                'tanggal_keluar' => $terkunci->tanggal_keluar?->toDateString(),
                'keterangan_keluar' => $terkunci->keterangan_keluar,
            ];
            $logPenonaktifan = $terkunci->log_penonaktifan_akun_id;

            $terkunci->update([
                'status' => StatusPtk::Aktif,
                'tanggal_keluar' => null,
                'keterangan_keluar' => null,
                'log_penonaktifan_akun_id' => null,
            ]);

            if ($logPenonaktifan !== null) {
                $this->userService->aktifkanKembaliSetelahStatusKeluar($pelaku, $terkunci->user, $logPenonaktifan);
            }

            $this->log(AksiKepegawaian::PtkDiaktifkanKembali, $pelaku, $terkunci, [
                'attributes' => ['status' => StatusPtk::Aktif->value, 'tanggal_keluar' => null, 'keterangan_keluar' => null],
                'old' => $lama,
            ]);

            return $ptk->refresh();
        });
    }

    /**
     * The account to link in mode "ada", or the reason it cannot be linked.
     *
     * @return array{User|null, string|null}
     */
    private function accountToLink(User $pelaku, mixed $userId): array
    {
        if (! is_int($userId) && ! (is_string($userId) && ctype_digit($userId))) {
            return [null, 'Pilih pengguna yang akan dihubungkan.'];
        }

        $user = User::query()->lockForUpdate()->find((int) $userId);

        if ($user === null) {
            return [null, 'Pengguna tidak ditemukan.'];
        }

        $alasan = $this->alasanTidakBisaDihubungkan($pelaku, $user);

        return $alasan === null ? [$user, null] : [null, $alasan];
    }

    /**
     * Akun $userId kalau $pelaku boleh menghubungkannya ke data guru/staf
     * baru (aturan yang sama dengan create()), selain itu null. Untuk form:
     * state form bisa dimanipulasi, jadi data akun lain tidak pernah tampil.
     */
    public function akunUntukDihubungkan(User $pelaku, mixed $userId): ?User
    {
        if (! is_int($userId) && ! (is_string($userId) && ctype_digit($userId))) {
            return null;
        }

        $user = User::query()->find((int) $userId);

        return $user !== null && $this->alasanTidakBisaDihubungkan($pelaku, $user) === null ? $user : null;
    }

    /**
     * Pencarian akun untuk form guru/staf: akun yang nama atau username-nya
     * memuat $cari (% dan _ dicocokkan harfiah) dan boleh dihubungkan
     * $pelaku menurut aturan create(), urut nama, paling banyak 50, sebagai
     * id => "Nama (username)". Akun yang sudah punya data guru/staf, siswa,
     * atau wali murid disaring di query hanya supaya tidak dibaca; aturan
     * lengkapnya tetap diperiksa per akun, jadi akun yang ditolak tidak
     * memotong 50 hasil.
     *
     * @return array<int, string>
     */
    public function cariAkunUntukDihubungkan(User $pelaku, string $cari): array
    {
        $pola = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cari).'%';
        $hasil = [];

        User::query()
            ->with(['ptk.user', 'siswa', 'waliMurid', 'roles'])
            ->whereDoesntHave('ptk')
            ->whereDoesntHave('siswa')
            ->whereDoesntHave('waliMurid')
            ->where(fn ($query) => $query
                ->where('name', 'like', $pola)
                ->orWhere('username', 'like', $pola))
            ->orderBy('name')
            ->orderBy('id')
            ->chunk(100, function ($akun) use ($pelaku, &$hasil): bool {
                foreach ($akun as $user) {
                    if ($this->alasanTidakBisaDihubungkan($pelaku, $user) === null) {
                        $hasil[(int) $user->getKey()] = "{$user->name} ({$user->username})";
                    }

                    if (count($hasil) === 50) {
                        return false;
                    }
                }

                return true;
            });

        return $hasil;
    }

    /**
     * Mengapa $pelaku tidak boleh menghubungkan $user ke data guru/staf
     * baru, atau null kalau boleh: akun belum punya data guru/staf, bukan
     * akun siswa, wali murid, atau perangkat presensi, dan boleh dikelola
     * $pelaku menurut UserService::canManageAccount (selain super admin,
     * tidak ada yang menghubungkan akun super admin atau operator, termasuk
     * akunnya sendiri).
     */
    private function alasanTidakBisaDihubungkan(User $pelaku, User $user): ?string
    {
        $user->loadMissing(['ptk.user', 'siswa', 'waliMurid', 'roles']);

        if ($user->ptk !== null) {
            return "Pengguna ini sudah terdaftar sebagai guru/staf: {$user->ptk->nama_lengkap}.";
        }

        if ($user->siswa !== null) {
            return self::PESAN_AKUN_SISWA;
        }

        if ($user->waliMurid !== null) {
            return self::PESAN_AKUN_WALI;
        }

        if ($user->hasRole(Peran::PerangkatPresensi->value)) {
            return self::PESAN_AKUN_PERANGKAT;
        }

        if (! $this->userService->canManageAccount($pelaku, $user)) {
            return 'Anda tidak boleh menghubungkan pengguna ini. Minta super admin untuk menghubungkannya.';
        }

        return null;
    }

    /**
     * Must run inside a transaction that locked the staff rows first.
     *
     * @param  array<string, mixed>  $data
     * @return array{jenis_ptk: string, status_kepegawaian_id: int, nip: string|null, nuptk: string|null, gelar_depan: string|null, gelar_belakang: string|null, kode: string|null, sertifikasi: bool, tahun_sertifikasi: int|null}
     *
     * @throws ValidationException
     */
    private function validateStaffFields(array $data, ?Ptk $ignore): array
    {
        $fields = ['jenis_ptk', 'status_kepegawaian_id', 'nip', 'nuptk', 'gelar_depan', 'gelar_belakang', 'kode', 'sertifikasi', 'tahun_sertifikasi'];
        $input = [];

        foreach ($fields as $field) {
            $value = $data[$field] ?? null;

            if (is_string($value)) {
                $value = self::normalizeSpaces($value);
                $value = $value === '' ? null : $value;
            }

            $input[$field] = $value;
        }

        if (is_string($input['kode'])) {
            $input['kode'] = mb_strtoupper($input['kode']);
        }

        $validator = Validator::make($input, [
            'jenis_ptk' => ['required', Rule::enum(JenisPtk::class)],
            'status_kepegawaian_id' => ['bail', 'required', 'integer', $this->selectableEmploymentStatus($ignore)],
            'nip' => ['bail', 'nullable', 'string', 'regex:/^\d{18}\z/', $this->notTakenBy('nip', $ignore)],
            'nuptk' => ['bail', 'nullable', 'string', 'regex:/^\d{16}\z/', $this->notTakenBy('nuptk', $ignore)],
            'gelar_depan' => ['nullable', 'string', 'max:50'],
            'gelar_belakang' => ['nullable', 'string', 'max:100'],
            'kode' => ['bail', 'nullable', 'string', 'max:10', 'regex:/^[A-Z0-9]+\z/', $this->notTakenBy('kode', $ignore)],
            'sertifikasi' => ['required', 'boolean'],
            'tahun_sertifikasi' => ['bail', 'nullable', 'digits:4', 'integer', 'min:1000', 'max:'.$this->waktuSekolah->sekarang()->year],
        ], [
            'nip.regex' => 'NIP harus terdiri dari tepat 18 digit angka.',
            'nuptk.regex' => 'NUPTK harus terdiri dari tepat 16 digit angka.',
            'kode.regex' => 'Kode hanya boleh berisi huruf dan angka, tanpa spasi.',
            'tahun_sertifikasi.max' => 'Tahun sertifikasi tidak boleh melewati tahun ini.',
        ], [
            'jenis_ptk' => 'jenis',
            'status_kepegawaian_id' => 'status kepegawaian',
            'nip' => 'NIP',
            'nuptk' => 'NUPTK',
            'gelar_depan' => 'gelar depan',
            'gelar_belakang' => 'gelar belakang',
            'kode' => 'kode',
            'sertifikasi' => 'sertifikasi',
            'tahun_sertifikasi' => 'tahun sertifikasi',
        ]);

        $validator->after(function (ValidatorInstance $validator): void {
            $data = $validator->getData();

            if (! filter_var($data['sertifikasi'] ?? false, FILTER_VALIDATE_BOOLEAN) && filled($data['tahun_sertifikasi'] ?? null)) {
                $validator->errors()->add('tahun_sertifikasi', 'Tahun sertifikasi hanya diisi kalau sudah sertifikasi.');
            }
        });

        /** @var array{jenis_ptk: string, status_kepegawaian_id: int|string, nip: string|null, nuptk: string|null, gelar_depan: string|null, gelar_belakang: string|null, kode: string|null, sertifikasi: bool|int|string, tahun_sertifikasi: int|string|null} $validated */
        $validated = $validator->validate();

        return [
            'jenis_ptk' => $validated['jenis_ptk'],
            'status_kepegawaian_id' => (int) $validated['status_kepegawaian_id'],
            'nip' => $validated['nip'],
            'nuptk' => $validated['nuptk'],
            'gelar_depan' => $validated['gelar_depan'],
            'gelar_belakang' => $validated['gelar_belakang'],
            'kode' => $validated['kode'],
            'sertifikasi' => filter_var($validated['sertifikasi'], FILTER_VALIDATE_BOOLEAN),
            'tahun_sertifikasi' => $validated['tahun_sertifikasi'] === null ? null : (int) $validated['tahun_sertifikasi'],
        ];
    }

    /**
     * An existing, active employment status, or the one $ignore already
     * holds. The chosen row is read with a shared lock.
     */
    private function selectableEmploymentStatus(?Ptk $ignore): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignore): void {
            $status = StatusKepegawaian::query()->sharedLock()->find($value);

            if ($status === null) {
                $fail('Status kepegawaian tidak ditemukan.');

                return;
            }

            if (! $status->status_aktif && $status->getKey() !== $ignore?->status_kepegawaian_id) {
                $fail("Status kepegawaian {$status->nama} sedang tidak aktif dan tidak bisa dipilih.");
            }
        };
    }

    /**
     * Unique rule whose message names the full name of the holder.
     */
    private function notTakenBy(string $kolom, ?Ptk $ignore): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($kolom, $ignore): void {
            $pemilik = Ptk::query()
                ->with('user')
                ->where($kolom, $value)
                ->when($ignore, fn ($query) => $query->whereKeyNot($ignore?->getKey()))
                ->first();

            if ($pemilik !== null) {
                $fail(self::LABEL_UNIK[$kolom]." ini sudah dipakai oleh {$pemilik->nama_lengkap}.");
            }
        };
    }

    /**
     * A guru who still teaches (running assignments or groups in the active
     * semester or later, or an active homeroom role) is not turned into
     * tendik. Runs after the PTK rows are locked; the counts are locking
     * reads (PenugasanMengajarService::tugasTerbukaTerkunci()).
     *
     * @throws ValidationException
     */
    private function pastikanTidakMengajarLagi(Ptk $ptk): void
    {
        $tugas = $this->penugasanMengajar->tugasTerbukaTerkunci($ptk);
        $bagian = array_values(array_filter([
            $tugas['penugasan'] > 0 ? "{$tugas['penugasan']} penugasan mengajar" : null,
            $tugas['kelompok'] > 0 ? "{$tugas['kelompok']} kelompok mapel pilihan" : null,
            $tugas['wali'] > 0 ? "{$tugas['wali']} perwalian aktif" : null,
        ]));

        if ($bagian === []) {
            return;
        }

        $daftar = count($bagian) === 1 ? $bagian[0] : implode(', ', array_slice($bagian, 0, -1)).', dan '.$bagian[count($bagian) - 1];

        throw ValidationException::withMessages(['jenis_ptk' => "{$ptk->nama_lengkap} masih punya {$daftar}, jadi tidak bisa diubah menjadi tendik."]);
    }

    /**
     * Must run first in the transaction, before the unique checks: the akun
     * identity lock (KunciIdentitas) before any row, then the staff rows for
     * NIP, NUPTK and kode.
     */
    private function lockStaffRows(): void
    {
        KunciIdentitas::kunci(JenisKunciIdentitas::Akun);
        Ptk::query()->lockForUpdate()->get(['id']);
    }

    private function lockStaffRow(Ptk $ptk): Ptk
    {
        return Ptk::query()->with('user')->lockForUpdate()->findOrFail($ptk->getKey());
    }

    private function ensureCanManage(User $pelaku, Ptk $ptk): void
    {
        if (! $this->userService->canManage($pelaku, $ptk->user)) {
            throw PelanggaranAturanPengguna::tidakBolehMengelola();
        }
    }

    /**
     * @param  array{attributes: array<string, mixed>, old: array<string, mixed>}  $changes
     */
    private function log(AksiKepegawaian $aksi, User $pelaku, Ptk $ptk, array $changes): void
    {
        activity(StatusKepegawaianService::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($ptk)
            ->event($aksi->value)
            ->withChanges($changes)
            ->log($aksi->label());
    }

    /**
     * The field errors $operasi throws, or none.
     *
     * @return array<string, list<string>>
     */
    private static function errorsOf(Closure $operasi): array
    {
        try {
            $operasi();
        } catch (ValidationException $exception) {
            /** @var array<string, list<string>> $errors */
            $errors = $exception->errors();

            return $errors;
        }

        return [];
    }

    /**
     * Collapse every run of whitespace, including Unicode spaces such as a
     * non-breaking space, into one ASCII space, and trim the ends.
     */
    private static function normalizeSpaces(string $value): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $value));
    }
}
