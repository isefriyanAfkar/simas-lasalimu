<?php

namespace App\Domains\Persuratan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Persuratan\Enums\AksiPersuratan;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis kode surat (klasifikasi yang ikut membentuk nomor
 * surat keluar, misalnya 421.3).
 *
 * Aturan:
 * - kode dipangkas, wajib, paling panjang 20 karakter, hanya angka yang
 *   dipisah titik (421.3, 800; bukan 421/3 karena garis miring memisahkan
 *   bagian nomor surat), unik (juga terhadap kode yang tidak aktif)
 * - nama dipangkas dan spasi di dalamnya dirapatkan, wajib, paling panjang
 *   150 karakter; nama boleh diubah kapan saja
 * - kode baru selalu aktif; statusnya hanya berubah lewat aktifkan() dan
 *   nonaktifkan(), tidak pernah lewat tambah()
 * - semua perubahan dicatat eksplisit di log aktivitas dalam transaksi yang
 *   sama dengan penulisannya
 *
 * Keunikan diperiksa di dalam transaksi; bila dua simpanan tetap bertabrakan,
 * KeunikanDatabase mengubah pelanggaran indeks unik menjadi galat field.
 * Penjaga pemakaian: kode tidak bisa diubah sesudah ada surat bernomor yang
 * memakainya (pastikanKodeBolehDiubah), dan tidak bisa dihapus bila dipakai
 * surat keluar mana pun, hanya dinonaktifkan (pastikanBolehDihapus); nama
 * boleh diubah kapan saja. Urutan kunci: baris kode_surat dulu, baru
 * pembacaan surat_keluar, sama dengan JenisDokumenSuratKeluar::beriNomor.
 */
class KodeSuratService
{
    public const string LOG_NAME = 'persuratan';

    /**
     * Dua simpanan pertama ke tabel kosong bisa saling deadlock pada kunci
     * celah; percobaan ulang lalu melihat baris yang lain dan gagal validasi.
     */
    private const int ATTEMPTS = 3;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'kode_surat_kode_unique' => ['kode', 'Kode ini baru saja dipakai kode surat lain. Periksa daftar, lalu simpan lagi.'],
    ];

    /**
     * @param  array{kode: string, nama: string}  $data
     *
     * @throws ValidationException
     */
    public function tambah(User $pelaku, array $data): KodeSurat
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): KodeSurat => DB::transaction(function () use ($pelaku, $data): KodeSurat {
            $valid = $this->validasi($this->rapikan($data), ['kode', 'nama'], null);

            $kodeSurat = KodeSurat::create(['kode' => $valid['kode'], 'nama' => $valid['nama'], 'aktif' => true]);

            $this->catat(AksiPersuratan::KodeSuratDitambah, $pelaku, $kodeSurat, ['kode' => $kodeSurat->kode, 'nama' => $kodeSurat->nama]);

            return $kodeSurat;
        }, self::ATTEMPTS));
    }

    /**
     * @throws ValidationException
     */
    public function ubahNama(User $pelaku, KodeSurat $kodeSurat, string $nama): KodeSurat
    {
        return DB::transaction(function () use ($pelaku, $kodeSurat, $nama): KodeSurat {
            $terkunci = $this->kunci($kodeSurat);
            $valid = $this->validasi($this->rapikan(['nama' => $nama]), ['nama'], $terkunci);

            if ($terkunci->nama !== $valid['nama']) {
                $lama = $terkunci->nama;
                $terkunci->update(['nama' => $valid['nama']]);
                $this->catat(AksiPersuratan::KodeSuratNamaDiubah, $pelaku, $terkunci, ['nama' => $terkunci->nama], ['nama' => $lama]);
            }

            return $kodeSurat->refresh();
        });
    }

    /**
     * @throws ValidationException
     */
    public function ubahKode(User $pelaku, KodeSurat $kodeSurat, string $kode): KodeSurat
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): KodeSurat => DB::transaction(function () use ($pelaku, $kodeSurat, $kode): KodeSurat {
            $terkunci = $this->kunci($kodeSurat);
            $valid = $this->validasi($this->rapikan(['kode' => $kode]), ['kode'], $terkunci);

            if ($terkunci->kode !== $valid['kode']) {
                $this->pastikanKodeBolehDiubah($terkunci);
                $lama = $terkunci->kode;
                $terkunci->update(['kode' => $valid['kode']]);
                $this->catat(AksiPersuratan::KodeSuratKodeDiubah, $pelaku, $terkunci, ['kode' => $terkunci->kode], ['kode' => $lama]);
            }

            return $kodeSurat->refresh();
        }, self::ATTEMPTS));
    }

    /**
     * Ubah kode dan nama sekaligus (formulir ubah): satu transaksi, jadi
     * kode tidak berubah bila namanya ditolak. Hanya bagian yang berbeda
     * yang ditulis dan dicatat.
     *
     * @param  array{kode: string, nama: string}  $data
     *
     * @throws ValidationException
     */
    public function ubah(User $pelaku, KodeSurat $kodeSurat, array $data): KodeSurat
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): KodeSurat => DB::transaction(function () use ($pelaku, $kodeSurat, $data): KodeSurat {
            $this->ubahNama($pelaku, $kodeSurat, $data['nama']);
            $this->ubahKode($pelaku, $kodeSurat, $data['kode']);

            return $kodeSurat->refresh();
        }, self::ATTEMPTS));
    }

    public function aktifkan(User $pelaku, KodeSurat $kodeSurat): KodeSurat
    {
        return $this->ubahStatus($pelaku, $kodeSurat, true);
    }

    public function nonaktifkan(User $pelaku, KodeSurat $kodeSurat): KodeSurat
    {
        return $this->ubahStatus($pelaku, $kodeSurat, false);
    }

    public function hapus(User $pelaku, KodeSurat $kodeSurat): void
    {
        DB::transaction(function () use ($pelaku, $kodeSurat): void {
            $terkunci = $this->kunci($kodeSurat);
            $this->pastikanBolehDihapus($terkunci);

            $this->catat(AksiPersuratan::KodeSuratDihapus, $pelaku, $terkunci, [], ['kode' => $terkunci->kode, 'nama' => $terkunci->nama]);
            $terkunci->delete();
        });
    }

    /**
     * Kode yang boleh dipilih untuk surat baru: hanya yang aktif, id => "kode
     * — nama", urut menurut kode. Layar tidak query sendiri.
     *
     * @return array<int, string>
     */
    public function pilihanAktif(): array
    {
        return KodeSurat::query()
            ->where('aktif', true)
            ->orderBy('kode')
            ->get(['id', 'kode', 'nama'])
            ->mapWithKeys(fn (KodeSurat $kodeSurat): array => [(int) $kodeSurat->getKey() => "{$kodeSurat->kode} — {$kodeSurat->nama}"])
            ->all();
    }

    /**
     * Tidak mengubah apa pun dan tidak mencatat apa pun bila statusnya sudah
     * sama dengan $aktif.
     */
    private function ubahStatus(User $pelaku, KodeSurat $kodeSurat, bool $aktif): KodeSurat
    {
        return DB::transaction(function () use ($pelaku, $kodeSurat, $aktif): KodeSurat {
            $terkunci = $this->kunci($kodeSurat);

            if ($terkunci->aktif !== $aktif) {
                $terkunci->update(['aktif' => $aktif]);
                $this->catat(
                    $aktif ? AksiPersuratan::KodeSuratDiaktifkan : AksiPersuratan::KodeSuratDinonaktifkan,
                    $pelaku,
                    $terkunci,
                    ['aktif' => $aktif],
                    ['aktif' => ! $aktif],
                );
            }

            return $kodeSurat->refresh();
        });
    }

    /**
     * Baca ulang baris dengan kunci lewat primary key, di dalam transaksi.
     */
    private function kunci(KodeSurat $kodeSurat): KodeSurat
    {
        return KodeSurat::query()->lockForUpdate()->findOrFail($kodeSurat->getKey());
    }

    /**
     * Penjaga "kode tidak bisa diubah sesudah ada surat bernomor yang
     * memakainya" (nomor surat sudah memuat kode itu). Dihitung dengan
     * sharedLock pada indeks kode_surat_id, di bawah kunci baris kode yang
     * sudah dipegang pemanggil.
     *
     * @throws ValidationException
     */
    private function pastikanKodeBolehDiubah(KodeSurat $kodeSurat): void
    {
        $jumlah = SuratKeluar::query()
            ->where('kode_surat_id', $kodeSurat->getKey())
            ->whereNotNull('nomor')
            ->sharedLock()
            ->count();

        if ($jumlah > 0) {
            throw ValidationException::withMessages(['kode' => "Kode {$kodeSurat->kode} tidak bisa diubah karena sudah dipakai oleh {$jumlah} surat bernomor. Ubah nama kodenya, atau nonaktifkan kode ini dan tambahkan kode baru."]);
        }
    }

    /**
     * Penjaga "kode yang sudah dipakai surat tidak dihapus, hanya
     * dinonaktifkan". Menghitung surat keluar apa pun (bernomor atau belum)
     * dengan sharedLock pada indeks kode_surat_id; foreign key
     * restrictOnDelete tetap penjaga terakhir.
     *
     * @throws ValidationException
     */
    private function pastikanBolehDihapus(KodeSurat $kodeSurat): void
    {
        $jumlah = SuratKeluar::query()
            ->where('kode_surat_id', $kodeSurat->getKey())
            ->sharedLock()
            ->count();

        if ($jumlah > 0) {
            throw ValidationException::withMessages(['kode' => "Kode {$kodeSurat->kode} sudah dipakai oleh {$jumlah} surat keluar; nonaktifkan saja."]);
        }
    }

    /**
     * @param  array<string, mixed>  $atribut
     * @param  array<string, mixed>  $lama
     */
    private function catat(AksiPersuratan $aksi, User $pelaku, KodeSurat $kodeSurat, array $atribut, array $lama = []): void
    {
        $log = activity(self::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($kodeSurat)
            ->event($aksi->value);

        $perubahan = [];

        if ($atribut !== []) {
            $perubahan['attributes'] = $atribut;
        }

        if ($lama !== []) {
            $perubahan['old'] = $lama;
        }

        $log->withChanges($perubahan)->log($aksi->label());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function rapikan(array $data): array
    {
        if (is_string($data['kode'] ?? null)) {
            $data['kode'] = trim($data['kode']);
        }

        if (is_string($data['nama'] ?? null)) {
            $data['nama'] = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $data['nama']));
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $kolom
     * @return array{kode?: string, nama?: string}
     *
     * @throws ValidationException
     */
    private function validasi(array $data, array $kolom, ?KodeSurat $abaikan): array
    {
        $aturan = [
            'kode' => ['bail', 'required', 'string', 'max:20', 'regex:/^[0-9]+(\.[0-9]+)*\z/', $this->tidakDipakaiKodeLain($abaikan)],
            'nama' => ['bail', 'required', 'string', 'max:150'],
        ];

        /** @var array{kode?: string, nama?: string} $valid */
        $valid = Validator::make(
            array_intersect_key($data, array_flip($kolom)),
            array_intersect_key($aturan, array_flip($kolom)),
            [
                'kode.required' => 'Kode surat wajib diisi.',
                'kode.max' => 'Kode surat paling panjang 20 karakter.',
                'kode.regex' => 'Kode surat hanya boleh berisi angka yang dipisah titik, misalnya 421.3. Garis miring tidak boleh karena memisahkan bagian nomor surat.',
                'nama.required' => 'Nama kode surat wajib diisi.',
                'nama.max' => 'Nama kode surat paling panjang 150 karakter.',
            ],
            ['kode' => 'kode', 'nama' => 'nama'],
        )->validate();

        return $valid;
    }

    /**
     * Aturan unik yang pesannya menyebut pemilik kode, dan menyebut bila
     * pemiliknya tidak aktif (bisa tersembunyi oleh filter status).
     */
    private function tidakDipakaiKodeLain(?KodeSurat $abaikan): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($abaikan): void {
            $pemilik = KodeSurat::query()
                ->where('kode', $value)
                ->when($abaikan, fn ($query) => $query->whereKeyNot($abaikan?->getKey()))
                ->first();

            if ($pemilik === null) {
                return;
            }

            $pesan = "Kode {$pemilik->kode} sudah dipakai oleh klasifikasi {$pemilik->nama}";

            $fail($pemilik->aktif
                ? "{$pesan}."
                : "{$pesan} yang sedang tidak aktif. Aktifkan lagi kode itu bila ingin memakainya.");
        };
    }
}
