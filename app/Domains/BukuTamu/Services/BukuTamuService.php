<?php

namespace App\Domains\BukuTamu\Services;

use App\Domains\BukuTamu\Enums\GolonganTamu;
use App\Domains\BukuTamu\Enums\JenisTamu;
use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanBukuTamu;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis buku tamu.
 *
 * - catat: kiriman publik. Ditolak bila formulir ditutup. Semua teks harus
 *   UTF-8 sah dan karakter kendali dibuang; nilai "jenis" di luar daftar
 *   ditolak, tidak diganti. Golongan diturunkan dari jenis (tamu tidak
 *   memilihnya), dan tanggal serta jam dari server (WaktuSekolah). Untuk
 *   orang tua/wali, nama siswa dan kelas diketik bebas, tanpa pencocokan
 *   data siswa.
 * - jebakan bot: kiriman yang mengisi kolom jebakan melewati aturan yang
 *   sama, lalu disimpan bertanda sampah tanpa penanda (bisa dipulihkan
 *   operator) dan dicatat di log "buku-tamu" hanya dengan nomornya.
 * - kiriman ganda: isian yang sama persis dalam JENDELA_GANDA_MENIT tidak
 *   disimpan dua kali. Baris kunci per sidik isian dipastikan dengan
 *   insertOrIgnore di luar transaksi, lalu dikunci lewat primary key di
 *   dalam transaksi, sehingga dua kiriman bersamaan berurutan.
 * - ubah golongan dan tanda sampah: hanya pemegang Update:BukuTamu, di
 *   bawah kunci baris, dan dicatat di log "buku-tamu" tanpa isi formulir.
 */
class BukuTamuService
{
    public const int JENDELA_GANDA_MENIT = 10;

    public const string LOG_NAME = 'buku-tamu';

    public const string PESAN_DITUTUP = 'Maaf, buku tamu sedang ditutup sementara. Silakan hubungi petugas di sekolah.';

    public const int JUMLAH_ORANG_MAKSIMUM = 200;

    public function __construct(private WaktuSekolah $waktuSekolah) {}

    public function formulirDibuka(): bool
    {
        return app(PengaturanBukuTamu::class)->formulir_dibuka;
    }

    /**
     * @param  array<string, mixed>  $isian
     * @param  bool  $dariJebakan  kolom jebakan bot terisi: disimpan bertanda sampah tanpa penanda
     * @return bool true bila disimpan; false bila kiriman ganda yang diabaikan
     *
     * @throws ValidationException
     */
    public function catat(array $isian, bool $dariJebakan = false): bool
    {
        if (! $this->formulirDibuka()) {
            throw ValidationException::withMessages(['formulir' => self::PESAN_DITUTUP]);
        }

        $data = $this->validasi($isian);
        $sidik = $this->sidik($data, $dariJebakan);
        $sekarang = $this->waktuSekolah->sekarang();

        DB::table('kunci_kiriman_tamu')->insertOrIgnore(['sidik' => $sidik]);

        return DB::transaction(function () use ($data, $sidik, $sekarang, $dariJebakan): bool {
            $terakhir = DB::table('kunci_kiriman_tamu')->where('sidik', $sidik)->lockForUpdate()->value('waktu_terakhir');

            if ($terakhir !== null && CarbonImmutable::parse($terakhir, (string) config('app.timezone'))->addMinutes(self::JENDELA_GANDA_MENIT)->isAfter($sekarang)) {
                return false;
            }

            $tamu = Tamu::query()->create($data + [
                'tanggal' => $sekarang->toDateString(),
                'waktu' => $sekarang,
                'ditandai_sampah_pada' => $dariJebakan ? $sekarang : null,
            ]);

            if ($dariJebakan) {
                activity(self::LOG_NAME)->causedByAnonymous()->performedOn($tamu)->event('tamu_jebakan_bot')
                    ->log('Kiriman kolom jebakan ditandai sampah');
            }

            DB::table('kunci_kiriman_tamu')->where('sidik', $sidik)->update(['waktu_terakhir' => $sekarang->toDateTimeString()]);

            return true;
        }, attempts: 3);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException bila golongan tidak dikenal
     */
    public function ubahGolongan(User $pelaku, Tamu $tamu, string $golongan): void
    {
        $this->pastikanBolehMengelola($pelaku);
        $baru = GolonganTamu::tryFrom($golongan);

        if ($baru === null) {
            throw ValidationException::withMessages(['golongan' => 'Golongan tidak dikenal. Pilih Umum atau Khusus.']);
        }

        DB::transaction(function () use ($pelaku, $tamu, $baru): void {
            $terkunci = Tamu::query()->lockForUpdate()->findOrFail($tamu->getKey());
            $lama = $terkunci->golongan;

            if ($lama === $baru) {
                return;
            }

            $terkunci->update(['golongan' => $baru]);

            activity(self::LOG_NAME)->causedBy($pelaku)->performedOn($terkunci)->event('golongan_tamu_diubah')
                ->withChanges(['old' => ['golongan' => $lama->value], 'attributes' => ['golongan' => $baru->value]])
                ->log('Golongan tamu diubah');
        });
    }

    /**
     * @throws AuthorizationException
     */
    public function tandaiSampah(User $pelaku, Tamu $tamu): void
    {
        $this->aturSampah($pelaku, $tamu, true);
    }

    /**
     * @throws AuthorizationException
     */
    public function batalTandaSampah(User $pelaku, Tamu $tamu): void
    {
        $this->aturSampah($pelaku, $tamu, false);
    }

    private function aturSampah(User $pelaku, Tamu $tamu, bool $sampah): void
    {
        $this->pastikanBolehMengelola($pelaku);

        DB::transaction(function () use ($pelaku, $tamu, $sampah): void {
            $terkunci = Tamu::query()->lockForUpdate()->findOrFail($tamu->getKey());

            if ($terkunci->adalahSampah() === $sampah) {
                return;
            }

            $terkunci->update([
                'ditandai_sampah_pada' => $sampah ? $this->waktuSekolah->sekarang() : null,
                'ditandai_sampah_oleh' => $sampah ? $pelaku->getKey() : null,
            ]);

            activity(self::LOG_NAME)->causedBy($pelaku)->performedOn($terkunci)
                ->event($sampah ? 'tamu_ditandai_sampah' : 'tanda_sampah_tamu_dibatalkan')
                ->log($sampah ? 'Isian tamu ditandai sampah' : 'Tanda sampah isian tamu dibatalkan');
        });
    }

    private function pastikanBolehMengelola(User $pelaku): void
    {
        if (! app(HakBukuTamu::class)->bolehMengelola($pelaku)) {
            throw new AuthorizationException('Anda tidak boleh mengubah buku tamu.');
        }
    }

    /**
     * @param  array<string, mixed>  $isian
     * @return array<string, mixed>
     */
    private function validasi(array $isian): array
    {
        $isian = $this->bersihkan($isian);
        $orangTua = ($isian['jenis'] ?? null) === JenisTamu::OrangTua->value;
        $teks = fn (bool $wajib, int $maksimum): array => [$wajib ? 'required' : 'nullable', 'bail', 'string', $this->utfSah(), "max:{$maksimum}"];

        $valid = Validator::make($isian, [
            'jenis' => ['required', 'bail', 'string', Rule::in(array_column(JenisTamu::cases(), 'value'))],
            'nama' => $teks(true, 100),
            'asal' => $teks(! $orangTua, 150),
            'nama_siswa' => $teks($orangTua, 100),
            'kelas' => $teks($orangTua, 20),
            'keperluan' => $teks(true, 500),
            'nomor_hp' => ['nullable', 'bail', 'string', 'max:20', 'regex:/\A\+?[0-9 ()\-]{6,20}\z/'],
            'saran' => $teks(false, 1000),
            'jumlah_orang' => ['nullable', 'bail', 'integer', 'min:1', 'max:'.self::JUMLAH_ORANG_MAKSIMUM],
            'nama_anggota' => $teks(false, 1000),
        ], [
            'jenis.required' => 'Pilih Anda datang sebagai apa.',
            'jenis.string' => 'Pilihan "Saya datang sebagai" tidak dikenal.',
            'jenis.in' => 'Pilihan "Saya datang sebagai" tidak dikenal.',
            'nama.required' => 'Nama wajib diisi.',
            'asal.required' => 'Asal atau instansi wajib diisi.',
            'nama_siswa.required' => 'Nama siswa wajib diisi.',
            'kelas.required' => 'Kelas siswa wajib diisi.',
            'keperluan.required' => 'Keperluan wajib diisi.',
            'nomor_hp.regex' => 'Nomor HP hanya boleh berisi angka (contoh 0812 3456 7890).',
            'jumlah_orang.integer' => 'Jumlah orang harus berupa angka.',
            'jumlah_orang.min' => 'Jumlah orang minimal 1.',
            'jumlah_orang.max' => 'Jumlah orang paling banyak :max.',
            '*.string' => 'Isian :attribute tidak sah.',
            '*.max' => 'Isian :attribute terlalu panjang (paling banyak :max huruf).',
        ], [
            'nama_siswa' => 'nama siswa',
            'nomor_hp' => 'nomor HP',
            'nama_anggota' => 'nama anggota',
            'jumlah_orang' => 'jumlah orang',
        ])->validate();

        $jenis = JenisTamu::from($valid['jenis']);

        return [
            'jenis' => $jenis,
            'golongan' => $jenis->golonganBawaan(),
            'nama' => $valid['nama'],
            'asal' => $orangTua ? null : $valid['asal'],
            'nama_siswa' => $orangTua ? $valid['nama_siswa'] : null,
            'kelas' => $orangTua ? $valid['kelas'] : null,
            'keperluan' => $valid['keperluan'],
            'nomor_hp' => $valid['nomor_hp'] ?? null,
            'saran' => $valid['saran'] ?? null,
            'jumlah_orang' => (int) ($valid['jumlah_orang'] ?? 1),
            'nama_anggota' => $valid['nama_anggota'] ?? null,
        ];
    }

    /**
     * Membuang karakter kendali (selain tab dan baris baru) dan spasi tepi;
     * teks kosong menjadi null. Nilai yang bukan teks, dan teks yang bukan
     * UTF-8 sah, dibiarkan supaya ditolak oleh validasi.
     *
     * @param  array<string, mixed>  $isian
     * @return array<string, mixed>
     */
    private function bersihkan(array $isian): array
    {
        return array_map(function (mixed $nilai): mixed {
            if (! is_string($nilai) || ! mb_check_encoding($nilai, 'UTF-8')) {
                return $nilai;
            }

            $bersih = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace(["\r\n", "\r"], "\n", $nilai)));

            return $bersih === '' ? null : $bersih;
        }, $isian);
    }

    private function utfSah(): Closure
    {
        return function (string $atribut, mixed $nilai, Closure $gagal): void {
            if (! mb_check_encoding($nilai, 'UTF-8')) {
                $gagal('Isian :attribute memuat karakter yang tidak sah.');
            }
        };
    }

    /**
     * Kiriman jebakan mendapat sidik tersendiri, supaya kiriman bot tidak
     * membuat kiriman tamu asli yang isinya sama dianggap ganda.
     *
     * @param  array<string, mixed>  $data
     */
    private function sidik(array $data, bool $dariJebakan): string
    {
        $pokok = array_map(
            fn (mixed $nilai): mixed => is_string($nilai) ? mb_strtolower($nilai) : $nilai,
            [$data['jenis']->value, $data['nama'], $data['asal'], $data['nama_siswa'], $data['kelas'], $data['keperluan'], $data['nomor_hp'], $data['saran'], $data['jumlah_orang'], $data['nama_anggota']],
        );

        if ($dariJebakan) {
            $pokok[] = 'jebakan';
        }

        return hash('sha256', (string) json_encode($pokok));
    }
}
