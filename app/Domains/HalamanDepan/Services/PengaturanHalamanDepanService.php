<?php

namespace App\Domains\HalamanDepan\Services;

use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\Foundation\Services\FotoTidakSah;
use App\Domains\Foundation\Services\UserService;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanHalamanDepan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\HalamanDepan\Enums\AlasanSambutanDisembunyikan;
use App\Domains\HalamanDepan\Enums\StatusPendaftaran;
use App\Domains\People\Models\Ptk;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Throwable;

/**
 * Satu-satunya penulis Pengaturan Halaman Depan.
 *
 * - Yang boleh menyimpan: pemegang Update:PengaturanHalamanDepan (operator
 *   dan super admin) yang akunnya aktif.
 * - Isian yang tidak dikirim tidak berubah. Teks dirapikan: karakter kendali
 *   dan spasi tepi dibuang, isian satu baris dijadikan satu baris, teks
 *   kosong menjadi null. Isinya disimpan sebagai teks biasa apa adanya.
 * - Syarat antarisian dinilai atas gabungan nilai tersimpan dan yang dikirim:
 *   judul wajib bila slide punya teks, foto, atau tombol; foto wajib
 *   berketerangan; tulisan dan tautan tombol berpasangan; pendaftaran aktif
 *   wajib punya tanggal mulai dan selesai.
 * - Tautan hanya http atau https; peta hanya alamat Google Maps berskema
 *   https.
 * - Teks dan foto sambutan masing-masing mengingat kepala sekolah saat isian
 *   itu terakhir diubah.
 * - Foto: nilainya unggahan baru, kosong (hapus), atau path yang sekarang
 *   tersimpan; berkasnya lewat FotoHalamanDepan. Berkas lama dihapus hanya
 *   sesudah commit, dan berkas baru dihapus bila penyimpanan gagal.
 * - Log "halaman-depan": tanggal, tautan, dan isian pendek dicatat lama dan
 *   barunya; teks panjang hanya "diubah" atau "dihapus", foto "diubah",
 *   "diganti", atau "dihapus".
 */
class PengaturanHalamanDepanService
{
    public const string IZIN = 'Update:PengaturanHalamanDepan';

    public const string LOG_NAME = 'halaman-depan';

    private const int PANJANG_TAUTAN = 2048;

    public const array ISIAN_FOTO = ['slide1_foto', 'slide2_foto', 'slide3_foto', 'sambutan_foto', 'pendaftaran_foto'];

    /** Slide yang tombolnya diisi operator; tombol slide 1 ditentukan sistem. */
    public const array SLIDE_BERTOMBOL = [2, 3];

    private const array ISIAN_BERPARAGRAF = ['sambutan_teks', 'pendaftaran_keterangan', 'jam_layanan'];

    private const array ISIAN_HANYA_PENANDA = [
        'slide1_teks', 'slide2_teks', 'slide3_teks',
        'slide1_foto_keterangan', 'slide2_foto_keterangan', 'slide3_foto_keterangan',
        'sambutan_teks', 'pendaftaran_keterangan', 'pendaftaran_foto_keterangan', 'jam_layanan',
    ];

    private const array HOST_PETA = ['maps.app.goo.gl', 'maps.google.com'];

    private const array HOST_PETA_BERAWALAN_MAPS = ['goo.gl', 'google.com', 'www.google.com', 'google.co.id', 'www.google.co.id'];

    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private CalonKepalaSekolah $calonKepalaSekolah,
        private FotoHalamanDepan $foto,
        private BukuTamuService $bukuTamu,
    ) {}

    public function bolehMengelola(User $pelaku): bool
    {
        return $pelaku->status_aktif && $pelaku->can(self::IZIN);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function simpan(User $pelaku, array $data): PengaturanHalamanDepan
    {
        if (! $this->bolehMengelola($pelaku)) {
            throw new AuthorizationException('Anda tidak boleh mengubah halaman depan.');
        }

        $data = $this->rapikan(array_intersect_key($data, $this->isian()));
        $fotoBaru = [];

        try {
            return DB::transaction(function () use ($pelaku, $data, &$fotoBaru): PengaturanHalamanDepan {
                // Dikunci supaya dua operator tidak saling menimpa foto.
                SettingsProperty::query()->where('group', PengaturanHalamanDepan::group())->lockForUpdate()->get();

                $pengaturan = $this->pengaturan();
                $pengaturan->refresh();
                $sebelum = $pengaturan->toArray();
                $sesudah = array_merge($sebelum, $data);

                $this->pastikanFotoSah($data, $sebelum);
                $this->validasi($sesudah);
                $sesudah['pendaftaran_diaktifkan'] = (bool) $sesudah['pendaftaran_diaktifkan'];

                foreach (self::ISIAN_FOTO as $isian) {
                    if ($sesudah[$isian] instanceof UploadedFile) {
                        $sesudah[$isian] = $fotoBaru[] = $this->simpanFoto($isian, $sesudah[$isian]);
                    }
                }

                $berubah = array_filter(
                    array_keys($data),
                    fn (string $isian): bool => $sesudah[$isian] !== $sebelum[$isian],
                );

                if ($berubah === []) {
                    return $pengaturan;
                }

                $kepala = app(PengaturanSekolah::class)->kepala_sekolah_ptk_id;

                foreach (array_intersect($berubah, ['sambutan_teks', 'sambutan_foto']) as $isian) {
                    $sesudah["{$isian}_kepsek_ptk_id"] = $sesudah[$isian] === null ? null : $kepala;
                }

                $pengaturan->fill($sesudah);
                $pengaturan->save();

                $this->catat($pelaku, $berubah, $sebelum, $sesudah);

                foreach (array_intersect($berubah, self::ISIAN_FOTO) as $isian) {
                    $lama = $sebelum[$isian];

                    if ($lama !== null) {
                        // Galat di sini dilaporkan saja: foto baru sudah tersimpan dan tidak boleh ikut dihapus.
                        DB::afterCommit(fn () => rescue(fn () => $this->foto->hapus($lama)));
                    }
                }

                return $pengaturan;
            });
        } catch (Throwable $galat) {
            foreach ($fotoBaru as $path) {
                $this->foto->hapus($path);
            }

            throw $galat;
        }
    }

    private function simpanFoto(string $isian, UploadedFile $unggahan): string
    {
        try {
            return $this->foto->simpan($unggahan);
        } catch (FotoTidakSah $galat) {
            throw ValidationException::withMessages([$isian => $galat->getMessage()]);
        }
    }

    /**
     * Nilai isian foto hanya boleh: unggahan baru, kosong (hapus), atau path
     * yang sekarang tersimpan di isian itu.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $sebelum
     *
     * @throws ValidationException
     */
    private function pastikanFotoSah(array $data, array $sebelum): void
    {
        foreach (array_intersect(self::ISIAN_FOTO, array_keys($data)) as $isian) {
            $nilai = $data[$isian];

            if ($nilai !== null && ! $nilai instanceof UploadedFile && $nilai !== $sebelum[$isian]) {
                throw ValidationException::withMessages([$isian => 'Foto ini sudah berubah. Muat ulang halaman lalu ulangi.']);
            }
        }
    }

    public function statusPendaftaran(): StatusPendaftaran
    {
        $pengaturan = $this->pengaturan();
        $mulai = $pengaturan->pendaftaran_tanggal_mulai;
        $selesai = $pengaturan->pendaftaran_tanggal_selesai;

        if (! $pengaturan->pendaftaran_diaktifkan || $mulai === null || $selesai === null) {
            return StatusPendaftaran::Tersembunyi;
        }

        $hariIni = $this->waktuSekolah->hariIni();

        return match (true) {
            $hariIni < $mulai => StatusPendaftaran::AkanDibuka,
            $hariIni <= $selesai => StatusPendaftaran::Dibuka,
            default => StatusPendaftaran::Ditutup,
        };
    }

    public function tautanWhatsapp(): ?string
    {
        $nomor = $this->pengaturan()->whatsapp;

        return $nomor === null ? null : "https://wa.me/{$nomor}";
    }

    /**
     * Sambutan yang boleh ditampilkan, dan sebab bila isian yang sudah ada
     * tidak ditampilkan.
     *
     * @return array{teks: ?string, foto: ?string, nama_kepala_sekolah: ?string, alasan_teks: ?string, alasan_foto: ?string}
     */
    public function sambutan(): array
    {
        $pengaturan = $this->pengaturan();
        $kepala = app(PengaturanSekolah::class)->kepala_sekolah_ptk_id;
        $aktif = $kepala !== null && $this->calonKepalaSekolah->aktif($kepala);

        $hasil = [
            'teks' => null,
            'foto' => null,
            'nama_kepala_sekolah' => $aktif ? Ptk::query()->find($kepala)?->nama_lengkap : null,
            'alasan_teks' => null,
            'alasan_foto' => null,
        ];

        foreach (['teks', 'foto'] as $bagian) {
            $isi = $pengaturan->{"sambutan_{$bagian}"};

            if ($isi === null) {
                continue;
            }

            $alasan = match (true) {
                ! $aktif => AlasanSambutanDisembunyikan::TanpaKepalaSekolah,
                $pengaturan->{"sambutan_{$bagian}_kepsek_ptk_id"} !== $kepala => AlasanSambutanDisembunyikan::KepalaSekolahBerganti,
                default => null,
            };

            if ($alasan === null) {
                $hasil[$bagian] = $isi;
            } else {
                $hasil["alasan_{$bagian}"] = $alasan->pesan();
            }
        }

        return $hasil;
    }

    /**
     * Bagian halaman depan yang sekarang tidak tampil, beserta sebabnya,
     * untuk diberitahukan kepada operator.
     *
     * @return list<string>
     */
    public function bagianTersembunyi(): array
    {
        $pengaturan = $this->pengaturan();
        $sambutan = $this->sambutan();
        $hasil = [];

        // Slide 1 selalu tampil: tanpa judul diisi nama sekolah.
        foreach ([2, 3] as $slide) {
            if ($pengaturan->{"slide{$slide}_judul"} === null) {
                $hasil[] = "Slide {$slide}: judul belum diisi.";
            }
        }

        if ($sambutan['nama_kepala_sekolah'] === null) {
            $hasil[] = 'Sambutan: '.AlasanSambutanDisembunyikan::TanpaKepalaSekolah->pesan();
        } elseif ($pengaturan->sambutan_teks === null) {
            $hasil[] = 'Sambutan: teks belum diisi, jadi seluruh bagiannya tidak tampil.';
        } else {
            if ($sambutan['alasan_teks'] !== null) {
                $hasil[] = "Teks sambutan: {$sambutan['alasan_teks']}";
            }

            if ($sambutan['alasan_foto'] !== null) {
                $hasil[] = "Foto sambutan: {$sambutan['alasan_foto']}";
            }
        }

        $status = $this->statusPendaftaran();

        if ($status === StatusPendaftaran::Tersembunyi) {
            $hasil[] = 'Pendaftaran: dimatikan atau tanggalnya belum lengkap.';
        } elseif ($status === StatusPendaftaran::Ditutup) {
            $hasil[] = 'Pendaftaran: sudah lewat. Hanya bagiannya yang tampil bertuliskan "Sudah ditutup"; slide, menu, dan kartunya hilang. Matikan bila tidak diperlukan lagi.';
        }

        if ($pengaturan->whatsapp === null) {
            $hasil[] = 'Tombol WhatsApp: nomor belum diisi.';
        }

        if ($pengaturan->jam_layanan === null) {
            $hasil[] = 'Jam layanan: belum diisi.';
        }

        if ($pengaturan->tautan_peta === null) {
            $hasil[] = 'Tombol peta: tautan Google Maps belum diisi.';
        }

        if (! $this->bukuTamu->formulirDibuka()) {
            $hasil[] = 'Kartu Isi Buku Tamu: formulir buku tamu sedang ditutup.';
        }

        return $hasil;
    }

    private function pengaturan(): PengaturanHalamanDepan
    {
        return app(PengaturanHalamanDepan::class);
    }

    /**
     * Isian yang boleh dikirim form, beserta namanya di pesan galat dan log.
     *
     * @return array<string, string>
     */
    private function isian(): array
    {
        $isian = [];

        foreach ([1, 2, 3] as $slide) {
            $isian += [
                "slide{$slide}_judul" => "Judul slide {$slide}",
                "slide{$slide}_teks" => "Teks slide {$slide}",
                "slide{$slide}_foto" => "Foto slide {$slide}",
                "slide{$slide}_foto_keterangan" => "Keterangan foto slide {$slide}",
            ];
        }

        foreach (self::SLIDE_BERTOMBOL as $slide) {
            $isian += [
                "slide{$slide}_tombol_teks" => "Tulisan tombol slide {$slide}",
                "slide{$slide}_tombol_tautan" => "Tautan tombol slide {$slide}",
            ];
        }

        return $isian + [
            'sambutan_teks' => 'Teks sambutan',
            'sambutan_foto' => 'Foto sambutan',
            'pendaftaran_foto' => 'Foto pendaftaran',
            'pendaftaran_diaktifkan' => 'Pendaftaran diaktifkan',
            'pendaftaran_tanggal_mulai' => 'Tanggal mulai pendaftaran',
            'pendaftaran_tanggal_selesai' => 'Tanggal selesai pendaftaran',
            'pendaftaran_keterangan' => 'Keterangan pendaftaran',
            'pendaftaran_tautan' => 'Tautan pendaftaran',
            'pendaftaran_foto_keterangan' => 'Keterangan foto pendaftaran',
            'tautan_peta' => 'Tautan Google Maps',
            'whatsapp' => 'Nomor WhatsApp',
            'jam_layanan' => 'Jam layanan',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function rapikan(array $data): array
    {
        foreach ($data as $isian => $nilai) {
            if (in_array($isian, self::ISIAN_FOTO, true)) {
                $data[$isian] = $nilai === '' ? null : $nilai;

                continue;
            }

            if (! is_string($nilai)) {
                continue;
            }

            $bersih = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace(["\r\n", "\r"], "\n", mb_scrub($nilai)));

            if (! in_array($isian, self::ISIAN_BERPARAGRAF, true)) {
                $bersih = (string) preg_replace('/\s+/u', ' ', $bersih);
            }

            $bersih = trim($bersih);

            if ($isian === 'whatsapp' && $bersih !== '') {
                $bersih = UserService::normalisasiNoHp($bersih);
            }

            $data[$isian] = $bersih === '' ? null : $bersih;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $nilai
     *
     * @throws ValidationException
     */
    private function validasi(array $nilai): void
    {
        $teks = fn (int $maksimum, string ...$syarat): array => [...$syarat, 'nullable', 'string', "max:{$maksimum}"];
        $tautan = fn (string ...$syarat): array => [...$syarat, 'nullable', 'string', 'max:'.self::PANJANG_TAUTAN, 'url:http,https'];
        $tanggal = ['required_if_accepted:pendaftaran_diaktifkan', 'nullable', 'date_format:Y-m-d'];

        $aturan = [
            'sambutan_teks' => $teks(2000),
            'pendaftaran_diaktifkan' => ['boolean'],
            'pendaftaran_tanggal_mulai' => $tanggal,
            'pendaftaran_tanggal_selesai' => filled($nilai['pendaftaran_tanggal_mulai'])
                ? [...$tanggal, 'after_or_equal:pendaftaran_tanggal_mulai']
                : $tanggal,
            'pendaftaran_keterangan' => $teks(1000),
            'pendaftaran_tautan' => $tautan(),
            'pendaftaran_foto_keterangan' => $teks(150, 'required_with:pendaftaran_foto'),
            'tautan_peta' => ['nullable', 'string', 'max:'.self::PANJANG_TAUTAN, 'url:https', $this->alamatGoogleMaps()],
            'whatsapp' => ['nullable', 'string', 'regex:/\A62[1-9]\d{7,12}\z/'],
            'jam_layanan' => $teks(150),
        ];

        foreach ([1, 2, 3] as $slide) {
            $s = "slide{$slide}";
            $pengisi = ["{$s}_teks", "{$s}_foto"];

            if (in_array($slide, self::SLIDE_BERTOMBOL, true)) {
                array_push($pengisi, "{$s}_tombol_teks", "{$s}_tombol_tautan");
                $aturan += [
                    "{$s}_tombol_teks" => $teks(30, "required_with:{$s}_tombol_tautan"),
                    "{$s}_tombol_tautan" => $tautan("required_with:{$s}_tombol_teks"),
                ];
            }

            $aturan += [
                "{$s}_judul" => $teks(80, 'required_with:'.implode(',', $pengisi)),
                "{$s}_teks" => $teks(200),
                "{$s}_foto_keterangan" => $teks(150, "required_with:{$s}_foto"),
            ];
        }

        Validator::make($nilai, $aturan, [
            'required_with' => ':attribute wajib diisi.',
            'required_if_accepted' => ':attribute wajib diisi selama pendaftaran diaktifkan.',
            'max.string' => ':attribute paling banyak :max huruf.',
            'url' => ':attribute harus alamat lengkap berawalan http:// atau https://.',
            'date_format' => ':attribute harus berupa tanggal yang sah.',
            'after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            'whatsapp.regex' => 'Nomor WhatsApp harus diawali 08, 62, atau +62 dan berisi 10 sampai 15 angka.',
            'string' => ':attribute tidak sah.',
        ], $this->isian())->validate();
    }

    /**
     * Hanya alamat Google Maps. Alamat lain di google.com (misalnya /url)
     * ditolak karena bisa mengalihkan ke situs lain; begitu juga ".." yang
     * dipakai browser untuk keluar dari /maps.
     */
    private function alamatGoogleMaps(): Closure
    {
        return function (string $atribut, mixed $nilai, Closure $gagal): void {
            $bagian = is_string($nilai) && preg_match('/[\\\\\s]/', $nilai) !== 1 ? parse_url($nilai) : false;
            $host = strtolower($bagian['host'] ?? '');
            $path = rawurldecode($bagian['path'] ?? '');

            $sah = is_array($bagian)
                && strtolower($bagian['scheme'] ?? '') === 'https'
                && ! isset($bagian['user']) && ! isset($bagian['pass']) && ! isset($bagian['port'])
                && ! in_array('..', preg_split('#[/\\\\]#', $path) ?: [], true)
                && (in_array($host, self::HOST_PETA, true)
                    || (in_array($host, self::HOST_PETA_BERAWALAN_MAPS, true) && ($path === '/maps' || str_starts_with($path, '/maps/'))));

            if (! $sah) {
                $gagal('Tautan peta harus alamat Google Maps berawalan https, misalnya https://maps.app.goo.gl/…');
            }
        };
    }

    /**
     * @param  array<int, string>  $berubah
     * @param  array<string, mixed>  $sebelum
     * @param  array<string, mixed>  $sesudah
     */
    private function catat(User $pelaku, array $berubah, array $sebelum, array $sesudah): void
    {
        $label = $this->isian();
        $baru = [];
        $lama = [];

        foreach ($berubah as $isian) {
            if (in_array($isian, self::ISIAN_FOTO, true)) {
                $baru[$label[$isian]] = match (true) {
                    $sesudah[$isian] === null => 'dihapus',
                    $sebelum[$isian] === null => 'diubah',
                    default => 'diganti',
                };

                continue;
            }

            if (in_array($isian, self::ISIAN_HANYA_PENANDA, true)) {
                $baru[$label[$isian]] = $sesudah[$isian] === null ? 'dihapus' : 'diubah';

                continue;
            }

            $baru[$label[$isian]] = $sesudah[$isian];
            $lama[$label[$isian]] = $sebelum[$isian];
        }

        activity(self::LOG_NAME)
            ->causedBy($pelaku)
            ->event('pengaturan_halaman_depan_diubah')
            ->withChanges(['attributes' => $baru, 'old' => $lama])
            ->log('Pengaturan halaman depan diubah');
    }
}
