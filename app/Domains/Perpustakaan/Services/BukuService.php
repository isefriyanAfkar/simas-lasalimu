<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\JenisBuku;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis daftar buku (tabel buku). Hanya Petugas
 * Perpustakaan (P-1) yang menulis; operator dan super admin tidak.
 *
 * Aturan:
 * - P-20: judul wajib (dipangkas, paling panjang 255); jenis salah satu
 *   JenisBuku; jumlah_total bilangan bulat 0 ke atas; tingkat kosong atau
 *   salah satu Tingkat; mapel kosong atau mapel aktif (mapel lama yang
 *   sudah nonaktif boleh dipertahankan apa adanya); tahun terbit kosong
 *   atau 1000 sampai tahun depan;
 * - P-21: jumlah_total hanya berubah lewat catatUlangTotal, yang juga
 *   menaikkan revisi_total (dasar rumus stok P-23, lihat StokBuku) dan
 *   mengisi total_dicatat_pada. Pencatatan ulang dengan angka sama tetap
 *   menaikkan revisi, karena petugas sudah menghitung ulang rak. ubah tidak
 *   pernah menyentuh total;
 * - P-22: buku yang sudah punya pinjaman apa pun tidak dihapus, hanya
 *   dinonaktifkan (buku nonaktif tidak bisa dipinjam, tetapi pinjaman yang
 *   masih terbuka tetap bisa dikembalikan); buku tanpa pinjaman boleh
 *   dihapus permanen;
 * - setiap perubahan dicatat di log "perpustakaan" dalam transaksi yang
 *   sama; ubah dan status tanpa perubahan tidak mencatat apa pun. Baris
 *   buku dikunci (lockForUpdate lewat primary key) sebelum diubah.
 */
class BukuService
{
    public const string LOG_NAME = 'perpustakaan';

    private const int ATTEMPTS = 3;

    public function __construct(private PetugasPerpustakaan $petugas, private WaktuSekolah $waktu) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function tambah(User $pelaku, array $data): Buku
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $data): Buku {
            $valid = $this->validasi($data, null, dengan_total: true);

            $buku = Buku::create([
                ...$valid,
                'revisi_total' => 0,
                'total_dicatat_pada' => $this->waktu->sekarang(),
                'aktif' => true,
            ]);

            $this->catat(AksiPerpustakaan::BukuDitambah, $pelaku, $buku, [
                'judul' => $buku->judul,
                'jenis' => $buku->jenis->value,
                'jumlah_total' => $buku->jumlah_total,
            ]);

            return $buku;
        }, self::ATTEMPTS);
    }

    /**
     * Mengubah isian buku. Kunci jumlah_total di $data diabaikan (P-21).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function ubah(User $pelaku, Buku $buku, array $data): Buku
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $buku, $data): Buku {
            $terkunci = $this->kunci($buku);
            $valid = $this->validasi($data, $terkunci, dengan_total: false);

            $terkunci->fill($valid);
            $berubah = $terkunci->getDirty();

            if ($berubah !== []) {
                $lama = array_intersect_key($terkunci->getOriginal(), $berubah);
                $terkunci->save();
                $this->catat(AksiPerpustakaan::BukuDiubah, $pelaku, $terkunci, $this->mentah($terkunci, array_keys($berubah)), $this->mentahDari($lama));
            }

            return $buku->refresh();
        }, self::ATTEMPTS);
    }

    /**
     * Mengganti jumlah_total dengan hasil hitung fisik terbaru (P-21).
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function catatUlangTotal(User $pelaku, Buku $buku, int $jumlah): Buku
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $buku, $jumlah): Buku {
            $terkunci = $this->kunci($buku);

            Validator::make(['jumlah_total' => $jumlah], [
                'jumlah_total' => ['required', 'integer', 'min:0', 'max:1000000'],
            ], [
                'jumlah_total.min' => 'Jumlah total tidak boleh negatif.',
                'jumlah_total.max' => 'Jumlah total terlalu besar.',
            ], ['jumlah_total' => 'jumlah total'])->validate();

            $lama = ['jumlah_total' => $terkunci->jumlah_total, 'revisi_total' => $terkunci->revisi_total];
            $terkunci->update([
                'jumlah_total' => $jumlah,
                'revisi_total' => $terkunci->revisi_total + 1,
                'total_dicatat_pada' => $this->waktu->sekarang(),
            ]);

            $this->catat(
                AksiPerpustakaan::BukuTotalDicatatUlang,
                $pelaku,
                $terkunci,
                ['jumlah_total' => $terkunci->jumlah_total, 'revisi_total' => $terkunci->revisi_total],
                $lama,
            );

            return $buku->refresh();
        }, self::ATTEMPTS);
    }

    /**
     * @throws AuthorizationException
     */
    public function aktifkan(User $pelaku, Buku $buku): Buku
    {
        return $this->ubahStatus($pelaku, $buku, true);
    }

    /**
     * @throws AuthorizationException
     */
    public function nonaktifkan(User $pelaku, Buku $buku): Buku
    {
        return $this->ubahStatus($pelaku, $buku, false);
    }

    /**
     * Menghapus buku yang belum pernah dipinjam (P-22).
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function hapus(User $pelaku, Buku $buku): void
    {
        $this->pastikanPetugas($pelaku);

        DB::transaction(function () use ($pelaku, $buku): void {
            $terkunci = $this->kunci($buku);

            $jumlah = Pinjaman::query()->where('buku_id', $terkunci->getKey())->sharedLock()->count();

            if ($jumlah > 0) {
                throw ValidationException::withMessages(['buku' => "Buku \"{$terkunci->judul}\" sudah dipakai oleh {$jumlah} pinjaman; nonaktifkan saja."]);
            }

            $this->catat(AksiPerpustakaan::BukuDihapus, $pelaku, $terkunci, [], ['judul' => $terkunci->judul, 'jumlah_total' => $terkunci->jumlah_total]);
            $terkunci->delete();
        }, self::ATTEMPTS);
    }

    /**
     * Mapel aktif yang boleh dipilih di formulir buku.
     *
     * @return array<int, string> id => nama
     */
    public function pilihanMapel(): array
    {
        return MataPelajaran::query()
            ->where('status_aktif', true)
            ->urutanTampilan()
            ->get(['id', 'nama'])
            ->mapWithKeys(fn (MataPelajaran $mapel): array => [(int) $mapel->getKey() => $mapel->nama])
            ->all();
    }

    /**
     * Tingkat kelas yang boleh dipilih di formulir buku.
     *
     * @return array<int, string> nilai => label
     */
    public function pilihanTingkat(): array
    {
        $opsi = [];

        foreach (Tingkat::cases() as $tingkat) {
            $opsi[$tingkat->value] = $tingkat->label();
        }

        return $opsi;
    }

    private function ubahStatus(User $pelaku, Buku $buku, bool $aktif): Buku
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $buku, $aktif): Buku {
            $terkunci = $this->kunci($buku);

            if ($terkunci->aktif !== $aktif) {
                $terkunci->update(['aktif' => $aktif]);
                $this->catat(
                    $aktif ? AksiPerpustakaan::BukuDiaktifkan : AksiPerpustakaan::BukuDinonaktifkan,
                    $pelaku,
                    $terkunci,
                    ['aktif' => $aktif],
                    ['aktif' => ! $aktif],
                );
            }

            return $buku->refresh();
        }, self::ATTEMPTS);
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanPetugas(User $pelaku): void
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Perpustakaan yang boleh mengelola buku.');
        }
    }

    /**
     * Baca ulang baris dengan kunci lewat primary key, di dalam transaksi.
     */
    private function kunci(Buku $buku): Buku
    {
        return Buku::query()->lockForUpdate()->findOrFail($buku->getKey());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validasi(array $data, ?Buku $sekarang, bool $dengan_total): array
    {
        $rapi = $this->rapikan($data);
        $kunci = ['judul', 'pengarang', 'penerbit', 'tahun_terbit', 'jenis', 'mata_pelajaran_id', 'tingkat', 'keterangan'];

        $aturan = [
            'judul' => ['required', 'string', 'max:255'],
            'pengarang' => ['nullable', 'string', 'max:150'],
            'penerbit' => ['nullable', 'string', 'max:150'],
            'tahun_terbit' => ['nullable', 'integer', 'min:1000', 'max:'.((int) $this->waktu->sekarang()->format('Y') + 1)],
            'jenis' => ['required', Rule::in(array_column(JenisBuku::cases(), 'value'))],
            'mata_pelajaran_id' => ['nullable', 'integer', $this->mapelHarusAktif($sekarang)],
            'tingkat' => ['nullable', 'integer', Rule::in(array_column(Tingkat::cases(), 'value'))],
            'keterangan' => ['nullable', 'string', 'max:2000'],
        ];

        if ($dengan_total) {
            $kunci[] = 'jumlah_total';
            $aturan['jumlah_total'] = ['required', 'integer', 'min:0', 'max:1000000'];
        }

        /** @var array<string, mixed> $valid */
        $valid = Validator::make(array_intersect_key($rapi, array_flip($kunci)), $aturan, [
            'judul.required' => 'Judul buku wajib diisi.',
            'judul.max' => 'Judul buku paling banyak 255 karakter.',
            'jenis.required' => 'Jenis buku wajib dipilih.',
            'jenis.in' => 'Jenis buku tidak dikenal.',
            'jumlah_total.required' => 'Jumlah total wajib diisi.',
            'jumlah_total.integer' => 'Jumlah total harus bilangan bulat.',
            'jumlah_total.min' => 'Jumlah total tidak boleh negatif.',
            'jumlah_total.max' => 'Jumlah total terlalu besar.',
            'tingkat.in' => 'Tingkat kelas tidak dikenal.',
            'tahun_terbit.min' => 'Tahun terbit tidak masuk akal.',
            'tahun_terbit.max' => 'Tahun terbit tidak boleh lebih dari tahun depan.',
        ], [
            'judul' => 'judul',
            'pengarang' => 'pengarang',
            'penerbit' => 'penerbit',
            'tahun_terbit' => 'tahun terbit',
            'mata_pelajaran_id' => 'mata pelajaran',
        ])->validate();

        return array_merge(
            ['pengarang' => null, 'penerbit' => null, 'tahun_terbit' => null, 'mata_pelajaran_id' => null, 'tingkat' => null, 'keterangan' => null],
            $valid,
        );
    }

    /**
     * @return Closure(string, mixed, Closure): void
     */
    private function mapelHarusAktif(?Buku $sekarang): Closure
    {
        return function (string $atribut, mixed $nilai, Closure $gagal) use ($sekarang): void {
            if (! is_int($nilai) || $nilai === $sekarang?->mata_pelajaran_id) {
                return;
            }

            if (! MataPelajaran::query()->whereKey($nilai)->where('status_aktif', true)->exists()) {
                $gagal('Mata pelajaran harus yang aktif.');
            }
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function rapikan(array $data): array
    {
        foreach (['judul', 'pengarang', 'penerbit', 'keterangan'] as $kunci) {
            if (array_key_exists($kunci, $data)) {
                $teks = is_string($data[$kunci]) ? trim((string) preg_replace('/\s+/u', ' ', $data[$kunci])) : $data[$kunci];
                $data[$kunci] = $teks === '' ? null : $teks;
            }
        }

        foreach (['tahun_terbit', 'mata_pelajaran_id', 'tingkat'] as $kunci) {
            if (array_key_exists($kunci, $data) && $data[$kunci] === '') {
                $data[$kunci] = null;
            }
        }

        return $data;
    }

    /**
     * @param  list<string>  $kunci
     * @return array<string, mixed>
     */
    private function mentah(Buku $buku, array $kunci): array
    {
        return $this->mentahDari(array_intersect_key($buku->getAttributes(), array_flip($kunci)));
    }

    /**
     * @param  array<string, mixed>  $atribut
     * @return array<string, mixed>
     */
    private function mentahDari(array $atribut): array
    {
        return array_map(fn (mixed $nilai): mixed => $nilai instanceof \BackedEnum ? $nilai->value : $nilai, $atribut);
    }

    /**
     * @param  array<string, mixed>  $atribut
     * @param  array<string, mixed>  $lama
     */
    private function catat(AksiPerpustakaan $aksi, User $pelaku, Buku $buku, array $atribut, array $lama = []): void
    {
        $perubahan = [];

        if ($atribut !== []) {
            $perubahan['attributes'] = $atribut;
        }

        if ($lama !== []) {
            $perubahan['old'] = $lama;
        }

        activity(self::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($buku)
            ->event($aksi->value)
            ->withChanges($perubahan)
            ->log($aksi->label());
    }
}
