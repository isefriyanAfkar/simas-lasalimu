<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\KategoriPoin;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis aturan_poin dari layar Aturan Poin (di luar seeder).
 *
 * Aturan:
 * - butir baru: pilih kategori yang ada (kategori saldo awal tidak bisa
 *   dipilih), kode unik (dipangkas dan dijadikan huruf besar; huruf, angka,
 *   titik, dan strip, paling panjang 20), uraian (spasi dirapatkan, paling
 *   panjang 500), dan poin bilangan bulat 1 sampai 100. Urutan diisi
 *   otomatis di akhir kategori. Pemicu otomatis tidak bisa diisi: butir
 *   berpemicu hanya berasal dari seeder.
 * - ubah: hanya uraian dan poin. Kode, kategori, pemicu, dan urutan tidak
 *   pernah berubah. Butir yang sudah dipakai catatan tetap boleh diubah
 *   bobotnya, karena setiap catatan menyimpan salinan poinnya.
 * - nonaktifkan dan aktifkan: dicatat eksplisit di log, di transaksi yang
 *   sama. Butir berpemicu otomatis (terlambat, alpa, bolos: II.A.1, II.B.1,
 *   II.B.4) tidak boleh dinonaktifkan karena poin otomatis dari presensi
 *   mencari butir itu; kalau dinonaktifkan, pencatatan otomatis berhenti.
 * - butir saldo awal tidak bisa diubah, dinonaktifkan, atau diduplikasi;
 *   ia hanya dipakai PoinService::catatSaldoAwal.
 * - butir tidak pernah dihapus (dirujuk catatan poin).
 *
 * Kode diperiksa di dalam transaksi yang lebih dulu mengunci baris kategori;
 * KeunikanDatabase mengubah pelanggaran indeks unik yang tetap terjadi
 * menjadi galat field. Tambah dan ubah dicatat oleh trait LogsActivity di
 * model; nonaktifkan dan aktifkan memakai update lewat query supaya trait
 * tidak mencatat log kedua untuk kejadian yang sama.
 */
class AturanPoinService
{
    public const string LOG_NAME = 'kesiswaan';

    private const int ATTEMPTS = 3;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'aturan_poin_kode_unique' => ['kode', 'Kode ini baru saja dipakai butir lain. Periksa daftar, lalu simpan lagi.'],
    ];

    public function __construct(private WaktuSekolah $waktuSekolah) {}

    /**
     * @param  array<string, mixed>  $data  kategori_poin_id, kode, uraian, poin
     *
     * @throws ValidationException
     */
    public function buat(array $data): AturanPoin
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): AturanPoin => DB::transaction(function () use ($data): AturanPoin {
            $kategoriId = is_numeric($data['kategori_poin_id'] ?? null) ? (int) $data['kategori_poin_id'] : null;
            $kategori = $kategoriId === null ? null : KategoriPoin::query()->lockForUpdate()->find($kategoriId);

            if (is_string($data['kode'] ?? null)) {
                $data['kode'] = mb_strtoupper(self::rapatkan($data['kode']));
            }

            if (is_string($data['uraian'] ?? null)) {
                $data['uraian'] = self::rapatkan($data['uraian']);
            }

            /** @var array{kategori_poin_id: int|string, kode: string, uraian: string, poin: int|string} $valid */
            $valid = Validator::make($data, [
                'kategori_poin_id' => ['bail', 'required', function (string $atribut, mixed $nilai, Closure $gagal) use ($kategori): void {
                    if ($kategori === null) {
                        $gagal('Pilih kategori yang ada.');
                    } elseif (self::kategoriSaldoAwal($kategori)) {
                        $gagal('Kategori saldo awal tidak bisa dipilih. Saldo awal hanya dicatat lewat layar Catatan Prestasi.');
                    }
                }],
                'kode' => ['bail', 'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9.\-]*\z/', $this->kodeBelumDipakai()],
                'uraian' => ['required', 'string', 'max:500'],
                'poin' => $this->aturanPoin(),
                'pemicu_otomatis' => ['prohibited'],
            ], $this->pesan())->validate();

            $urutan = (int) AturanPoin::query()->where('kategori_poin_id', $valid['kategori_poin_id'])->max('urutan');

            return AturanPoin::create([
                'kategori_poin_id' => (int) $valid['kategori_poin_id'],
                'kode' => $valid['kode'],
                'uraian' => $valid['uraian'],
                'poin' => (int) $valid['poin'],
                'pemicu_otomatis' => null,
                'urutan' => $urutan + 1,
            ]);
        }, self::ATTEMPTS));
    }

    /**
     * Hanya uraian dan poin; kunci lain di $data diabaikan.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function ubah(AturanPoin $aturan, array $data): AturanPoin
    {
        return DB::transaction(function () use ($aturan, $data): AturanPoin {
            $terkunci = AturanPoin::query()->lockForUpdate()->findOrFail($aturan->getKey());
            $this->tolakSaldoAwal($terkunci, 'diubah');

            if (is_string($data['uraian'] ?? null)) {
                $data['uraian'] = self::rapatkan($data['uraian']);
            }

            /** @var array{uraian: string, poin: int|string} $valid */
            $valid = Validator::make($data, [
                'uraian' => ['required', 'string', 'max:500'],
                'poin' => $this->aturanPoin(),
            ], $this->pesan())->validate();

            $terkunci->update(['uraian' => $valid['uraian'], 'poin' => (int) $valid['poin']]);

            return $terkunci;
        });
    }

    /**
     * Tidak melakukan apa-apa, dan tidak mencatat log, kalau butir sudah
     * nonaktif.
     *
     * @throws ValidationException
     */
    public function nonaktifkan(User $pelaku, AturanPoin $aturan): AturanPoin
    {
        return DB::transaction(function () use ($pelaku, $aturan): AturanPoin {
            $terkunci = AturanPoin::query()->lockForUpdate()->findOrFail($aturan->getKey());
            $this->tolakSaldoAwal($terkunci, 'dinonaktifkan');

            if ($terkunci->pemicu_otomatis !== null) {
                throw ValidationException::withMessages(['aturan' => "Butir {$terkunci->kode} dipakai sistem untuk mencatat poin otomatis dari presensi, jadi tidak bisa dinonaktifkan. Kalau perlu, ubah bobot poinnya saja."]);
            }

            if (! $terkunci->aktif()) {
                return $terkunci;
            }

            $this->simpanStatus($pelaku, $terkunci, $this->waktuSekolah->sekarang(), 'aturan_dinonaktifkan', 'Aturan poin dinonaktifkan');

            return $terkunci->refresh();
        });
    }

    /**
     * Tidak melakukan apa-apa, dan tidak mencatat log, kalau butir sudah
     * aktif.
     *
     * @throws ValidationException
     */
    public function aktifkan(User $pelaku, AturanPoin $aturan): AturanPoin
    {
        return DB::transaction(function () use ($pelaku, $aturan): AturanPoin {
            $terkunci = AturanPoin::query()->lockForUpdate()->findOrFail($aturan->getKey());

            if ($terkunci->aktif()) {
                return $terkunci;
            }

            $this->simpanStatus($pelaku, $terkunci, null, 'aturan_diaktifkan', 'Aturan poin diaktifkan');

            return $terkunci->refresh();
        });
    }

    /**
     * Kategori yang boleh dipilih untuk butir baru, urut menurut urutan
     * kategori: id => "I.A KEPRIBADIAN" (atau "Prestasi"). Kategori saldo
     * awal tidak termasuk.
     *
     * @return array<int, string>
     */
    public function pilihanKategori(): array
    {
        return KategoriPoin::query()
            ->orderBy('urutan')
            ->get()
            ->reject(fn (KategoriPoin $kategori): bool => self::kategoriSaldoAwal($kategori))
            ->mapWithKeys(fn (KategoriPoin $kategori): array => [(int) $kategori->getKey() => $kategori->label()])
            ->all();
    }

    /**
     * Update lewat query, bukan lewat model, supaya trait LogsActivity tidak
     * mencatat log kedua.
     */
    private function simpanStatus(User $pelaku, AturanPoin $aturan, mixed $dinonaktifkanPada, string $event, string $deskripsi): void
    {
        AturanPoin::query()->whereKey($aturan->getKey())->update(['dinonaktifkan_pada' => $dinonaktifkanPada, 'updated_at' => $this->waktuSekolah->sekarang()]);

        activity(self::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($aturan)
            ->event($event)
            ->withProperties(['kode' => $aturan->kode])
            ->log($deskripsi);
    }

    /**
     * @throws ValidationException
     */
    private function tolakSaldoAwal(AturanPoin $aturan, string $kataKerja): void
    {
        if ($aturan->kode === AturanPoin::KODE_SALDO_AWAL) {
            throw ValidationException::withMessages(['aturan' => "Butir saldo awal tidak bisa {$kataKerja}. Butir ini hanya dipakai untuk memindahkan poin dari aplikasi lama."]);
        }
    }

    private static function kategoriSaldoAwal(KategoriPoin $kategori): bool
    {
        return $kategori->kode === KategoriPoin::KODE_SALDO_AWAL && $kategori->jenis === JenisPoin::Pelanggaran && $kategori->bab === null;
    }

    /**
     * @return list<string>
     */
    private function aturanPoin(): array
    {
        return ['bail', 'required', 'integer', 'between:1,100'];
    }

    /**
     * @return array<string, string>
     */
    private function pesan(): array
    {
        return [
            'kode.regex' => 'Kode hanya boleh berisi huruf, angka, titik, dan strip, tanpa spasi.',
            'kode.max' => 'Kode paling panjang 20 karakter.',
            'uraian.required' => 'Uraian wajib diisi.',
            'uraian.max' => 'Uraian paling panjang 500 karakter.',
            'poin.required' => 'Poin wajib diisi, bilangan bulat antara 1 dan 100.',
            'poin.integer' => 'Poin harus bilangan bulat antara 1 dan 100.',
            'poin.between' => 'Poin harus antara 1 dan 100.',
            'pemicu_otomatis.prohibited' => 'Pemicu otomatis tidak bisa diisi di sini. Butir berpemicu hanya berasal dari data acuan.',
        ];
    }

    /**
     * Aturan kode unik yang pesannya menyebut pemilik kode, termasuk kalau
     * pemiliknya sedang nonaktif (bisa tersembunyi oleh saringan daftar).
     */
    private function kodeBelumDipakai(): Closure
    {
        return function (string $atribut, mixed $nilai, Closure $gagal): void {
            $pemilik = AturanPoin::query()->where('kode', $nilai)->first();

            if ($pemilik === null) {
                return;
            }

            $gagal($pemilik->aktif()
                ? "Kode {$pemilik->kode} sudah dipakai oleh butir lain."
                : "Kode {$pemilik->kode} sudah dipakai oleh butir yang sedang nonaktif. Aktifkan lagi butir itu bila ingin memakainya.");
        };
    }

    private static function rapatkan(string $nilai): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $nilai));
    }
}
