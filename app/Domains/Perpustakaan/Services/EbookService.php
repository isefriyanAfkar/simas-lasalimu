<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Models\Ebook;
use BackedEnum;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis daftar e-book (tabel ebook), hanya oleh Petugas
 * Perpustakaan (P-1).
 *
 * Aturan:
 * - P-20 (berlaku juga di sini): judul wajib (dipangkas, paling panjang
 *   255); tingkat kosong atau salah satu Tingkat; mapel kosong atau mapel
 *   aktif (mapel lama yang sudah nonaktif boleh dipertahankan);
 * - P-24: url wajib berskema http atau https (skema lain seperti
 *   javascript:, data:, file:, atau ftp: ditolak), paling panjang 2048
 *   karakter; e-book hanya tautan, tidak dirujuk data lain, sehingga boleh
 *   dihapus permanen, dan penghapusan dicatat di log;
 * - setiap perubahan dicatat di log "perpustakaan" dalam transaksi yang
 *   sama; ubah dan status tanpa perubahan tidak mencatat apa pun.
 */
class EbookService
{
    public const string LOG_NAME = 'perpustakaan';

    private const int ATTEMPTS = 3;

    public function __construct(private PetugasPerpustakaan $petugas) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function tambah(User $pelaku, array $data): Ebook
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $data): Ebook {
            $ebook = Ebook::create([...$this->validasi($data, null), 'aktif' => true]);

            $this->catat(AksiPerpustakaan::EbookDitambah, $pelaku, $ebook, [
                'judul' => $ebook->judul,
                'url' => $ebook->url,
            ]);

            return $ebook;
        }, self::ATTEMPTS);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function ubah(User $pelaku, Ebook $ebook, array $data): Ebook
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $ebook, $data): Ebook {
            $terkunci = $this->kunci($ebook);
            $terkunci->fill($this->validasi($data, $terkunci));
            $berubah = $terkunci->getDirty();

            if ($berubah !== []) {
                $lama = $this->mentah(array_intersect_key($terkunci->getOriginal(), $berubah));
                $terkunci->save();
                $this->catat(AksiPerpustakaan::EbookDiubah, $pelaku, $terkunci, $this->mentah(array_intersect_key($terkunci->getAttributes(), $berubah)), $lama);
            }

            return $ebook->refresh();
        }, self::ATTEMPTS);
    }

    /**
     * @throws AuthorizationException
     */
    public function aktifkan(User $pelaku, Ebook $ebook): Ebook
    {
        return $this->ubahStatus($pelaku, $ebook, true);
    }

    /**
     * @throws AuthorizationException
     */
    public function nonaktifkan(User $pelaku, Ebook $ebook): Ebook
    {
        return $this->ubahStatus($pelaku, $ebook, false);
    }

    /**
     * @throws AuthorizationException
     */
    public function hapus(User $pelaku, Ebook $ebook): void
    {
        $this->pastikanPetugas($pelaku);

        DB::transaction(function () use ($pelaku, $ebook): void {
            $terkunci = $this->kunci($ebook);

            $this->catat(AksiPerpustakaan::EbookDihapus, $pelaku, $terkunci, [], ['judul' => $terkunci->judul, 'url' => $terkunci->url]);
            $terkunci->delete();
        }, self::ATTEMPTS);
    }

    private function ubahStatus(User $pelaku, Ebook $ebook, bool $aktif): Ebook
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $ebook, $aktif): Ebook {
            $terkunci = $this->kunci($ebook);

            if ($terkunci->aktif !== $aktif) {
                $terkunci->update(['aktif' => $aktif]);
                $this->catat(
                    $aktif ? AksiPerpustakaan::EbookDiaktifkan : AksiPerpustakaan::EbookDinonaktifkan,
                    $pelaku,
                    $terkunci,
                    ['aktif' => $aktif],
                    ['aktif' => ! $aktif],
                );
            }

            return $ebook->refresh();
        }, self::ATTEMPTS);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validasi(array $data, ?Ebook $sekarang): array
    {
        foreach (['judul', 'url'] as $kunci) {
            if (array_key_exists($kunci, $data) && is_string($data[$kunci])) {
                $teks = trim((string) preg_replace('/\s+/u', ' ', $data[$kunci]));
                $data[$kunci] = $teks === '' ? null : $teks;
            }
        }

        foreach (['mata_pelajaran_id', 'tingkat'] as $kunci) {
            if (array_key_exists($kunci, $data) && $data[$kunci] === '') {
                $data[$kunci] = null;
            }
        }

        /** @var array<string, mixed> $valid */
        $valid = Validator::make(array_intersect_key($data, array_flip(['judul', 'url', 'mata_pelajaran_id', 'tingkat'])), [
            'judul' => ['required', 'string', 'max:255'],
            'url' => ['required', 'string', 'max:2048', 'url:http,https'],
            'mata_pelajaran_id' => ['nullable', 'integer', $this->mapelHarusAktif($sekarang)],
            'tingkat' => ['nullable', 'integer', Rule::in(array_column(Tingkat::cases(), 'value'))],
        ], [
            'judul.required' => 'Judul e-book wajib diisi.',
            'judul.max' => 'Judul e-book paling banyak 255 karakter.',
            'url.required' => 'Alamat e-book wajib diisi.',
            'url.url' => 'Alamat e-book harus berawalan http:// atau https://.',
            'url.max' => 'Alamat e-book paling banyak 2048 karakter.',
            'tingkat.in' => 'Tingkat kelas tidak dikenal.',
        ], [
            'mata_pelajaran_id' => 'mata pelajaran',
        ])->validate();

        return array_merge(['mata_pelajaran_id' => null, 'tingkat' => null], $valid);
    }

    /**
     * @return Closure(string, mixed, Closure): void
     */
    private function mapelHarusAktif(?Ebook $sekarang): Closure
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
     * @throws AuthorizationException
     */
    private function pastikanPetugas(User $pelaku): void
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Perpustakaan yang boleh mengelola e-book.');
        }
    }

    private function kunci(Ebook $ebook): Ebook
    {
        return Ebook::query()->lockForUpdate()->findOrFail($ebook->getKey());
    }

    /**
     * @param  array<string, mixed>  $atribut
     * @return array<string, mixed>
     */
    private function mentah(array $atribut): array
    {
        return array_map(fn (mixed $nilai): mixed => $nilai instanceof BackedEnum ? $nilai->value : $nilai, $atribut);
    }

    /**
     * @param  array<string, mixed>  $atribut
     * @param  array<string, mixed>  $lama
     */
    private function catat(AksiPerpustakaan $aksi, User $pelaku, Ebook $ebook, array $atribut, array $lama = []): void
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
            ->performedOn($ebook)
            ->event($aksi->value)
            ->withChanges($perubahan)
            ->log($aksi->label());
    }
}
