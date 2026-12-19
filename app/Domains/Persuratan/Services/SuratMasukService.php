<?php

namespace App\Domains\Persuratan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Persuratan\Enums\AksiPersuratan;
use App\Domains\Persuratan\Enums\SifatSurat;
use App\Domains\Persuratan\Models\SuratMasuk;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use finfo;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis tabel surat_masuk. Surat masuk bukan dokumen resmi:
 * tanpa persetujuan, QR, atau disposisi.
 *
 * - catat: nomor agenda (tahun dari tanggal terima, urut dari
 *   PenghitungNomorSurat jenis 'masuk') diberikan di dalam transaksi
 *   (attempts 3); barisnya dipastikan lebih dulu di luar transaksi. Isian
 *   diperiksa sebelum penghitung disentuh, jadi isian tak sah tidak
 *   menghabiskan nomor. Pindaian opsional.
 * - koreksi: mengubah isian (bukan pindaian). Nomor agenda tidak pernah
 *   berubah, juga tidak bisa dipindahkan ke tahun lain lewat tanggal terima.
 *   Log hanya memuat id, nomor agenda, dan NAMA kolom yang berubah, tanpa
 *   nilai (nama dan HP pengantar tidak masuk log).
 * - gantiPindaian: mengganti atau melepas (null) pindaian; berkas lama
 *   dihapus sesudah commit, hanya bila ada di folder milik Service ini.
 * - batal: alasan wajib (paling banyak 500 karakter); nomor agenda tetap
 *   terpakai; tidak ada hapus. Surat batal tidak bisa dikoreksi, dibatalkan
 *   lagi, atau diganti pindaiannya.
 *
 * Pindaian: disk DISK (privat), folder FOLDER/{tahun 4 digit}/{nama berkas},
 * isi PDF, JPEG, atau PNG (dibaca dari isi berkas, bukan ekstensi), paling
 * besar PINDAIAN_MAKS_KB. Path datang sebagai path final di disk (berkas
 * sudah diunggah layar ke folder itu); Service memeriksa path berada di
 * folder itu, berkasnya ada dan sah, dan belum dipakai surat lain. Path
 * tidak pernah menjadi URL; penyajian lewat pathPindaianUntukDisajikan.
 *
 * Hanya Petugas Persuratan aktif yang boleh menulis.
 */
class SuratMasukService
{
    public const string FOLDER = 'pindaian-surat-masuk';

    public const string DISK = 'local';

    public const int PINDAIAN_MAKS_KB = 5120;

    /** @var list<string> */
    public const array PINDAIAN_MIME = ['application/pdf', 'image/jpeg', 'image/png'];

    public const string PESAN_PINDAIAN = 'Pindaian tidak valid. Unggah PDF, JPG, atau PNG paling besar 5 MB.';

    public const string JENIS_PENGHITUNG = 'masuk';

    public const int BATAS_ALASAN = 500;

    private const int ATTEMPTS = 3;

    /**
     * Kolom isian yang boleh dikoreksi, dalam urutan penulisan log.
     *
     * @var list<string>
     */
    private const array KOLOM_ISIAN = [
        'tanggal_terima', 'nomor_surat', 'tanggal_surat', 'instansi_pengirim', 'hal', 'sifat',
        'pengantar_nama', 'pengantar_hp', 'nomor_paket', 'penerima_nama',
    ];

    public function __construct(
        private PetugasPersuratan $petugas,
        private PenghitungNomorSurat $penghitung,
        private WaktuSekolah $waktu,
    ) {}

    /**
     * @param  array<string, mixed>  $data  isian (lihat KOLOM_ISIAN) dan
     *                                      pindaian opsional (path final di disk)
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function catat(User $pelaku, array $data): SuratMasuk
    {
        $this->pastikanPetugas($pelaku);

        $rapi = $this->validasiIsian($data);
        $rapi['pindaian'] = $this->validasiPindaian($data['pindaian'] ?? null, null);
        $tahun = CarbonImmutable::parse($rapi['tanggal_terima'])->year;

        $this->penghitung->pastikanBaris(self::JENIS_PENGHITUNG, $tahun);

        return DB::transaction(function () use ($pelaku, $rapi, $tahun): SuratMasuk {
            $urut = $this->penghitung->berikutnya(self::JENIS_PENGHITUNG, $tahun);

            $baris = SuratMasuk::query()->create([
                ...$rapi,
                'tahun' => $tahun,
                'urut' => $urut,
                'dicatat_oleh' => $pelaku->getKey(),
            ]);

            $this->catatLog($pelaku, $baris, AksiPersuratan::SuratMasukDicatat);

            return $baris;
        }, self::ATTEMPTS);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function koreksi(User $pelaku, SuratMasuk $suratMasuk, array $data): SuratMasuk
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $suratMasuk, $data): SuratMasuk {
            $baris = $this->kunciYangBelumBatal($suratMasuk);
            $rapi = $this->validasiIsian($data);

            if (CarbonImmutable::parse($rapi['tanggal_terima'])->year !== $baris->tahun) {
                throw ValidationException::withMessages(['tanggal_terima' => "Tanggal terima harus di tahun {$baris->tahun}, sesuai nomor agenda surat ini."]);
            }

            $berubah = [];

            foreach (self::KOLOM_ISIAN as $kolom) {
                if ($this->nilaiTersimpan($baris, $kolom) !== $rapi[$kolom]) {
                    $berubah[] = $kolom;
                }
            }

            if ($berubah !== []) {
                $baris->update($rapi);
                $this->catatLog($pelaku, $baris, AksiPersuratan::SuratMasukDikoreksi, ['kolom' => $berubah]);
            }

            return $baris;
        });
    }

    /**
     * Mengganti pindaian dengan path final yang baru, atau melepasnya (null).
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function gantiPindaian(User $pelaku, SuratMasuk $suratMasuk, ?string $path): SuratMasuk
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $suratMasuk, $path): SuratMasuk {
            $baris = $this->kunciYangBelumBatal($suratMasuk);
            $lama = $baris->pindaian;
            $baru = $this->validasiPindaian($path, $baris);

            $baris->update(['pindaian' => $baru]);
            $this->catatLog($pelaku, $baris, AksiPersuratan::SuratMasukPindaianDiganti);

            if ($lama !== null && $lama !== $baru && $this->diFolderSendiri($lama)) {
                DB::afterCommit(fn () => Storage::disk(self::DISK)->delete($lama));
            }

            return $baris;
        });
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function batal(User $pelaku, SuratMasuk $suratMasuk, string $alasan): SuratMasuk
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $suratMasuk, $alasan): SuratMasuk {
            $baris = $this->kunciYangBelumBatal($suratMasuk);

            $valid = Validator::make(
                ['alasan_batal' => trim($alasan)],
                ['alasan_batal' => ['required', 'string', 'max:'.self::BATAS_ALASAN]],
                [
                    'alasan_batal.required' => 'Alasan pembatalan wajib diisi.',
                    'alasan_batal.max' => 'Alasan pembatalan paling banyak '.self::BATAS_ALASAN.' karakter.',
                ],
            )->validate();

            $baris->update([
                'dibatalkan_pada' => $this->waktu->sekarang(),
                'dibatalkan_oleh' => $pelaku->getKey(),
                'alasan_batal' => $valid['alasan_batal'],
            ]);

            $this->catatLog($pelaku, $baris, AksiPersuratan::SuratMasukDibatalkan);

            return $baris;
        });
    }

    /**
     * Path pindaian bila boleh disajikan: di folder milik Service ini dan
     * berkasnya ada di disk; selain itu null. Dipakai rute pindaian, yang
     * tidak pernah menyajikan path lain dan tidak pernah memakai URL.
     */
    public function pathPindaianUntukDisajikan(SuratMasuk $suratMasuk): ?string
    {
        $path = $suratMasuk->pindaian;

        if ($path === null || ! $this->diFolderSendiri($path) || ! Storage::disk(self::DISK)->exists($path)) {
            return null;
        }

        return $path;
    }

    /**
     * Tipe MIME berkas pindaian dari ISI berkasnya, hanya bila termasuk
     * PINDAIAN_MIME; selain itu null (tidak disajikan).
     */
    public function mimePindaian(string $path): ?string
    {
        if (! $this->diFolderSendiri($path) || ! Storage::disk(self::DISK)->exists($path)) {
            return null;
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer((string) Storage::disk(self::DISK)->get($path));

        return in_array($mime, self::PINDAIAN_MIME, true) ? $mime : null;
    }

    /**
     * Folder tujuan unggahan layar untuk satu tahun: FOLDER/{tahun 4 digit}.
     */
    public function folderUntukTahun(int $tahun): string
    {
        return self::FOLDER.'/'.sprintf('%04d', $tahun);
    }

    /**
     * Membuang unggahan layar yang tidak jadi dipakai (misalnya isian
     * ditolak sesudah berkasnya tersimpan): hanya bila path ada di folder
     * milik Service ini dan tidak dipakai surat mana pun.
     */
    public function buangUnggahanTakTerpakai(?string $path): void
    {
        if ($path === null || ! $this->diFolderSendiri($path)) {
            return;
        }

        if (SuratMasuk::query()->where('pindaian', $path)->exists()) {
            return;
        }

        Storage::disk(self::DISK)->delete($path);
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanPetugas(User $pelaku): void
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Persuratan yang boleh mengelola surat masuk.');
        }
    }

    /**
     * Baris dikunci lewat primary key dan harus belum batal.
     *
     * @throws ValidationException
     */
    private function kunciYangBelumBatal(SuratMasuk $suratMasuk): SuratMasuk
    {
        $baris = SuratMasuk::query()->lockForUpdate()->findOrFail($suratMasuk->getKey());

        if ($baris->sudahBatal()) {
            throw ValidationException::withMessages(['surat' => 'Surat masuk ini sudah dibatalkan dan tidak bisa diubah lagi.']);
        }

        return $baris;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> isian rapi: string dipangkas dan spasi
     *                              dirapatkan, kosong menjadi null (kolom opsional)
     *
     * @throws ValidationException
     */
    private function validasiIsian(array $data): array
    {
        $masukan = [];

        foreach (self::KOLOM_ISIAN as $kolom) {
            $nilai = $data[$kolom] ?? null;

            if ($nilai instanceof CarbonInterface) {
                $nilai = $nilai->toDateString();
            } elseif ($nilai instanceof SifatSurat) {
                $nilai = $nilai->value;
            }

            $masukan[$kolom] = is_string($nilai) ? (preg_replace('/\s+/u', ' ', trim($nilai)) ?? '') : $nilai;

            if ($masukan[$kolom] === '') {
                $masukan[$kolom] = null;
            }
        }

        $valid = Validator::make($masukan, [
            'tanggal_terima' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->waktu->hariIni()],
            'nomor_surat' => ['required', 'string', 'max:100'],
            'tanggal_surat' => ['required', 'date_format:Y-m-d'],
            'instansi_pengirim' => ['required', 'string', 'max:200'],
            'hal' => ['required', 'string', 'max:255'],
            'sifat' => ['required', Rule::enum(SifatSurat::class)],
            'pengantar_nama' => ['nullable', 'string', 'max:100'],
            'pengantar_hp' => ['nullable', 'string', 'min:6', 'max:20', 'regex:/^\+?[0-9]+$/'],
            'nomor_paket' => ['nullable', 'string', 'max:60'],
            'penerima_nama' => ['nullable', 'string', 'max:100'],
        ], [
            'tanggal_terima.required' => 'Tanggal terima wajib diisi.',
            'tanggal_terima.date_format' => 'Tanggal terima tidak valid.',
            'tanggal_terima.before_or_equal' => 'Tanggal terima tidak boleh di masa depan.',
            'nomor_surat.required' => 'Nomor surat wajib diisi.',
            'nomor_surat.max' => 'Nomor surat paling banyak 100 karakter.',
            'tanggal_surat.required' => 'Tanggal surat wajib diisi.',
            'tanggal_surat.date_format' => 'Tanggal surat tidak valid.',
            'instansi_pengirim.required' => 'Instansi pengirim wajib diisi.',
            'instansi_pengirim.max' => 'Instansi pengirim paling banyak 200 karakter.',
            'hal.required' => 'Hal wajib diisi.',
            'hal.max' => 'Hal paling banyak 255 karakter.',
            'sifat.required' => 'Sifat surat wajib dipilih.',
            'sifat.enum' => 'Sifat surat tidak valid.',
            'pengantar_nama.max' => 'Nama pengantar paling banyak 100 karakter.',
            'pengantar_hp.min' => 'Nomor HP pengantar minimal 6 karakter.',
            'pengantar_hp.max' => 'Nomor HP pengantar paling banyak 20 karakter.',
            'pengantar_hp.regex' => 'Nomor HP pengantar hanya boleh angka, dengan tanda + di depan bila perlu.',
            'nomor_paket.max' => 'Nomor paket paling banyak 60 karakter.',
            'penerima_nama.max' => 'Nama penerima paling banyak 100 karakter.',
        ])->validate();

        return array_intersect_key($valid + $masukan, array_flip(self::KOLOM_ISIAN));
    }

    /**
     * Path pindaian dari form dipercaya hanya bila ada di folder milik
     * Service ini, berkasnya ada di disk, sah (isi dan ukuran), dan belum
     * dipakai surat lain. Livewire bisa dimanipulasi, jadi FileUpload bukan
     * bukti unggahan.
     *
     * @throws ValidationException
     */
    private function validasiPindaian(mixed $path, ?SuratMasuk $abaikan): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $gagal = fn (): never => throw ValidationException::withMessages(['pindaian' => self::PESAN_PINDAIAN]);

        if (! is_string($path) || ! $this->bisaDisimpan($path, $abaikan)) {
            $gagal();
        }

        return $path;
    }

    private function bisaDisimpan(string $path, ?SuratMasuk $abaikan): bool
    {
        $disk = Storage::disk(self::DISK);

        if (! $this->diFolderSendiri($path) || ! $disk->exists($path) || $disk->size($path) > self::PINDAIAN_MAKS_KB * 1024) {
            return false;
        }

        $dipakaiLain = SuratMasuk::query()
            ->where('pindaian', $path)
            ->when($abaikan !== null, fn ($query) => $query->whereKeyNot($abaikan?->getKey()))
            ->exists();

        if ($dipakaiLain) {
            return false;
        }

        return in_array((new finfo(FILEINFO_MIME_TYPE))->buffer((string) $disk->get($path)), self::PINDAIAN_MIME, true);
    }

    /**
     * Path berbentuk FOLDER/{4 digit}/{nama berkas} tanpa garis miring
     * ekstra, titik ganda, atau garis miring terbalik.
     */
    private function diFolderSendiri(string $path): bool
    {
        return preg_match('#^'.preg_quote(self::FOLDER, '#').'/\d{4}/[^/\\\\]+$#', $path) === 1
            && ! str_contains($path, '..');
    }

    private function nilaiTersimpan(SuratMasuk $baris, string $kolom): ?string
    {
        $nilai = $baris->getAttribute($kolom);

        return match (true) {
            $nilai instanceof CarbonInterface => $nilai->toDateString(),
            $nilai instanceof SifatSurat => $nilai->value,
            default => $nilai,
        };
    }

    /**
     * Log aktivitas: hanya id, nomor agenda (tahun/urut), dan properti
     * tambahan yang tidak berisi nilai isian.
     *
     * @param  array<string, mixed>  $tambahan
     */
    private function catatLog(User $pelaku, SuratMasuk $baris, AksiPersuratan $aksi, array $tambahan = []): void
    {
        activity(KodeSuratService::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($baris)
            ->event($aksi->value)
            ->withProperties(['id' => $baris->getKey(), 'nomor_agenda' => $baris->tahun.'/'.$baris->urut, ...$tambahan])
            ->log($aksi->label());
    }
}
