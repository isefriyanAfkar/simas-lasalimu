<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis mata pelajaran.
 *
 * Aturan:
 * - kode dipangkas dan dijadikan huruf besar, lalu 2 sampai 10 huruf dan
 *   angka, unik
 * - nama dipangkas dan spasi di dalamnya dirapatkan menjadi satu (sadar
 *   Unicode, jadi spasi tak terputus yang ditempel dihitung spasi), paling
 *   panjang 100 karakter, unik (tanpa membedakan huruf besar, sesuai
 *   collation kolomnya)
 * - urutan boleh kosong, bilangan bulat 0 sampai 65535, tidak harus unik
 * - jenis salah satu JenisMapel; mapel baru tanpa jenis menjadi umum, ubah
 *   tanpa jenis mempertahankannya. Mapel tidak menyimpan JP: jamnya milik
 *   penugasan mengajar atau kelompok
 * - layanan (LayananMapel: BK atau perpustakaan) hanya boleh diisi untuk
 *   mapel berjenis Layanan; ubah tanpa layanan mempertahankannya, dan
 *   layanan dikosongkan kalau jenisnya bukan Layanan lagi
 * - mapel baru selalu aktif; statusnya hanya berubah lewat deactivate() dan
 *   activate(), tidak pernah lewat create() atau update()
 * - mapel tidak pernah dihapus
 *
 * Keunikan diperiksa di dalam transaksi yang lebih dulu mengunci baris
 * mapel, sehingga dua simpanan berjalan bergantian; KeunikanDatabase
 * mengubah pelanggaran indeks unik yang tetap terjadi menjadi galat field.
 */
class MataPelajaranService
{
    /**
     * Two first saves into an empty table can deadlock on the gap lock; the
     * retry then sees the other row and fails validation.
     */
    private const int ATTEMPTS = 3;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'mata_pelajaran_kode_unique' => ['kode', 'Kode ini baru saja dipakai mata pelajaran lain. Periksa daftar, lalu simpan lagi.'],
        'mata_pelajaran_nama_unique' => ['nama', 'Nama ini baru saja dipakai mata pelajaran lain. Periksa daftar, lalu simpan lagi.'],
    ];

    /**
     * @param  array{kode: string, nama: string, jenis?: string, layanan?: string|null, urutan?: int|string|null}  $data
     *
     * @throws ValidationException
     */
    public function create(array $data): MataPelajaran
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): MataPelajaran => DB::transaction(
            fn (): MataPelajaran => MataPelajaran::create(['jenis' => JenisMapel::Umum, ...$this->validate($data, null), 'status_aktif' => true]),
            self::ATTEMPTS,
        ));
    }

    /**
     * @param  array{kode: string, nama: string, jenis?: string, layanan?: string|null, urutan?: int|string|null}  $data
     *
     * @throws ValidationException
     */
    public function update(MataPelajaran $mataPelajaran, array $data): MataPelajaran
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): MataPelajaran => DB::transaction(function () use ($mataPelajaran, $data): MataPelajaran {
            $valid = $this->validate($data, $mataPelajaran);

            if (isset($valid['jenis'])) {
                $this->pastikanJenisBolehBerubah($mataPelajaran, $valid['jenis']);
            }

            $mataPelajaran->update($valid);

            return $mataPelajaran;
        }, self::ATTEMPTS));
    }

    public function deactivate(User $pelaku, MataPelajaran $mataPelajaran): MataPelajaran
    {
        return $this->changeStatus($pelaku, $mataPelajaran, false);
    }

    public function activate(User $pelaku, MataPelajaran $mataPelajaran): MataPelajaran
    {
        return $this->changeStatus($pelaku, $mataPelajaran, true);
    }

    /**
     * Does nothing, and logs nothing, when the status is already $aktif.
     */
    private function changeStatus(User $pelaku, MataPelajaran $mataPelajaran, bool $aktif): MataPelajaran
    {
        return DB::transaction(function () use ($pelaku, $mataPelajaran, $aktif): MataPelajaran {
            $terkunci = MataPelajaran::query()->lockForUpdate()->findOrFail($mataPelajaran->getKey());

            if ($terkunci->status_aktif === $aktif) {
                return $mataPelajaran->refresh();
            }

            $terkunci->update(['status_aktif' => $aktif]);
            AktivitasAkademik::logStatusChange(
                $aktif ? AksiAkademik::MataPelajaranDiaktifkan : AksiAkademik::MataPelajaranDinonaktifkan,
                $pelaku,
                $terkunci,
                $aktif,
            );

            return $mataPelajaran->refresh();
        });
    }

    /**
     * Wajib berjalan di dalam transaksi: baris mapel dikunci lebih dulu
     * supaya dua simpanan bersamaan tidak sama-sama lolos pemeriksaan unik.
     * layanan hanya ada di hasil kalau dikirim atau kalau harus dikosongkan
     * karena jenisnya bukan Layanan.
     *
     * @param  array<string, mixed>  $data
     * @return array{kode: string, nama: string, urutan: int|null, jenis?: JenisMapel, layanan?: LayananMapel|null}
     *
     * @throws ValidationException
     */
    private function validate(array $data, ?MataPelajaran $ignore): array
    {
        MataPelajaran::query()->lockForUpdate()->get(['id']);

        if (is_string($data['kode'] ?? null)) {
            $data['kode'] = mb_strtoupper(self::normalizeSpaces($data['kode']));
        }

        if (is_string($data['nama'] ?? null)) {
            $data['nama'] = self::normalizeSpaces($data['nama']);
        }

        /** @var array{kode: string, nama: string, jenis?: string, layanan?: string|null, urutan?: int|string|null} $validated */
        $validated = Validator::make($data, [
            'kode' => ['bail', 'required', 'string', 'between:2,10', 'regex:/^[A-Z0-9]+\z/', $this->notTakenBy('kode', $ignore)],
            'nama' => ['bail', 'required', 'string', 'max:100', $this->notTakenBy('nama', $ignore)],
            'jenis' => ['sometimes', 'required', 'string', Rule::in(array_column(JenisMapel::cases(), 'value'))],
            'layanan' => ['sometimes', 'nullable', 'string', Rule::in(array_column(LayananMapel::cases(), 'value'))],
            'urutan' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ], [
            'kode.regex' => 'Kode hanya boleh berisi huruf dan angka, tanpa spasi.',
            'jenis.required' => 'Jenis mata pelajaran tidak dikenal.',
            'jenis.in' => 'Jenis mata pelajaran tidak dikenal.',
            'layanan.string' => 'Layanan tidak dikenal.',
            'layanan.in' => 'Layanan tidak dikenal.',
        ], [
            'kode' => 'kode',
            'nama' => 'nama',
            'jenis' => 'jenis',
            'layanan' => 'layanan',
            'urutan' => 'urutan',
        ])->validate();

        $urutan = $validated['urutan'] ?? null;

        $hasil = [
            'kode' => $validated['kode'],
            'nama' => $validated['nama'],
            'urutan' => $urutan === null || $urutan === '' ? null : (int) $urutan,
        ];

        if (isset($validated['jenis'])) {
            $hasil['jenis'] = JenisMapel::from($validated['jenis']);
        }

        $jenis = $hasil['jenis'] ?? $ignore->jenis ?? JenisMapel::Umum;
        $layanan = isset($validated['layanan']) ? LayananMapel::from($validated['layanan']) : null;

        if ($layanan !== null && $jenis !== JenisMapel::Layanan) {
            throw ValidationException::withMessages(['layanan' => 'Layanan hanya untuk mata pelajaran berjenis Layanan.']);
        }

        if (array_key_exists('layanan', $validated) || $jenis !== JenisMapel::Layanan) {
            $hasil['layanan'] = $layanan;
        }

        return $hasil;
    }

    /**
     * A subject taught per rombel (penugasan_mengajar) cannot become
     * pilihan, which is taught only through groups; a subject with groups
     * (kelompok_mapel_pilihan) must stay pilihan. Runs after the subject
     * rows are locked, and counts with a locking read, the same direction
     * (subject, then assignments) as PenugasanMengajarService.
     *
     * @throws ValidationException
     */
    private function pastikanJenisBolehBerubah(MataPelajaran $mataPelajaran, JenisMapel $baru): void
    {
        if ($mataPelajaran->jenis === JenisMapel::Pilihan && $baru !== JenisMapel::Pilihan) {
            $jumlahKelompok = KelompokMapelPilihan::query()->where('mata_pelajaran_id', $mataPelajaran->getKey())->sharedLock()->count();

            if ($jumlahKelompok > 0) {
                throw ValidationException::withMessages(['jenis' => "{$mataPelajaran->nama} dipakai oleh {$jumlahKelompok} kelompok mapel pilihan, jadi harus tetap berjenis pilihan."]);
            }

            return;
        }

        if ($baru !== JenisMapel::Pilihan || $mataPelajaran->jenis === JenisMapel::Pilihan) {
            return;
        }

        $jumlah = PenugasanMengajar::query()->where('mata_pelajaran_id', $mataPelajaran->getKey())->sharedLock()->count();

        if ($jumlah > 0) {
            throw ValidationException::withMessages(['jenis' => "{$mataPelajaran->nama} dipakai oleh {$jumlah} penugasan mengajar per rombel, jadi tidak bisa dijadikan mapel pilihan."]);
        }
    }

    /**
     * Unique rule whose message names the subject that already holds the
     * value, and says so when that subject is inactive (it may be hidden by
     * the status filter, and can be activated again instead).
     */
    private function notTakenBy(string $kolom, ?MataPelajaran $ignore): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($kolom, $ignore): void {
            $pemilik = MataPelajaran::query()
                ->where($kolom, $value)
                ->when($ignore, fn ($query) => $query->whereKeyNot($ignore?->getKey()))
                ->first();

            if ($pemilik === null) {
                return;
            }

            $pesan = $kolom === 'kode'
                ? "Kode {$pemilik->kode} sudah dipakai oleh mata pelajaran {$pemilik->nama}"
                : "Nama ini sudah dipakai oleh mata pelajaran {$pemilik->kode}";

            $fail($pemilik->status_aktif
                ? "{$pesan}."
                : "{$pesan} yang sedang tidak aktif. Aktifkan lagi mata pelajaran itu bila ingin memakainya.");
        };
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
