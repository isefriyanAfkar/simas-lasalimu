<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\AksiPengaturan;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Enums\ZonaWaktu;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use BackedEnum;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Satu-satunya penulis pengaturan sekolah (identitas dan pengaturan cetak).
 *
 * Aturan:
 * - hanya super_admin yang boleh menyimpan;
 * - nama_sekolah wajib; npsn, kalau diisi, tepat 8 digit;
 * - zona_waktu WIB, WITA, atau WIT (ZonaWaktu); simpan tanpa zona_waktu
 *   mempertahankan zona tersimpan. Sesudah commit zona itu menjadi zona
 *   waktu aplikasi (terapkanZonaWaktu), seperti saat boot. Waktu yang sudah
 *   tersimpan sebagai TIMESTAMP atau DATETIME tidak dikonversi;
 * - kepala_sekolah_ptk_id, kalau diisi dan diubah, harus guru berstatus
 *   aktif (bukan tendik). Kepala sekolah tersimpan yang kemudian bukan
 *   guru aktif tidak menghalangi penyimpanan isian lain; layar memberi
 *   peringatan lewat kepalaSekolahBukanGuruAktif. PTK dibaca lewat kontrak CalonKepalaSekolah
 *   (diisi People), jadi Foundation tidak bergantung pada People. Tidak
 *   ada tabel riwayat jabatan; pergantiannya tercatat di log (lihat
 *   bawah) dan dokumen resmi menyalin penanda tangan saat disetujui;
 * - pembina_kesiswaan_ptk_id, kalau diisi dan diubah, harus guru berstatus
 *   aktif (kontrak CalonPembinaKesiswaan, diisi People); boleh kosong.
 *   Pembina tersimpan yang kemudian tidak aktif tidak menghalangi
 *   penyimpanan isian lain;
 * - tempat_tanda_tangan paling banyak 100 huruf;
 * - kop_instansi daftar baris: spasi tepi dipangkas, baris kosong dibuang,
 *   lalu paling banyak 5 baris dan 150 huruf per baris;
 * - setiap perubahan dicatat (log "pengaturan") dengan nilai lama dan baru,
 *   di transaksi yang sama;
 * - path logo dan logo_instansi diterima hanya kalau sama dengan yang
 *   tersimpan, atau berada di folder masing-masing (LOGO_DIRECTORY,
 *   LOGO_INSTANSI_DIRECTORY) dan filenya ada di disk;
 * - logo yang diganti atau dihapus dibuang filenya sesudah transaksi
 *   commit, jadi simpan yang gagal tidak menghilangkan logo; yang dihapus
 *   hanya file di folder logo itu sendiri.
 *
 * Pembacaan untuk panel (namaPanel, urlLogo) tidak pernah melempar: sebelum
 * tabel pengaturan ada, misalnya saat `php artisan migrate` pertama di
 * server baru, hasilnya null dan panel memakai APP_NAME tanpa logo.
 */
class PengaturanSekolahService
{
    public const string LOGO_DISK = 'public';

    public const string LOGO_DIRECTORY = 'logo-sekolah';

    public const string LOGO_INSTANSI_DIRECTORY = 'logo-instansi';

    public const int BARIS_KOP_MAKS = 5;

    private const string LOG_NAME = 'pengaturan';

    /**
     * @var list<string>
     */
    private const array FIELDS = [
        'nama_sekolah', 'npsn', 'jenjang', 'alamat', 'telepon', 'email', 'logo', 'zona_waktu',
        'kepala_sekolah_ptk_id', 'pembina_kesiswaan_ptk_id', 'tempat_tanda_tangan', 'kop_instansi', 'logo_instansi',
    ];

    /**
     * Folder milik setiap isian logo.
     *
     * @var array<string, string>
     */
    private const array FOLDER_LOGO = ['logo' => self::LOGO_DIRECTORY, 'logo_instansi' => self::LOGO_INSTANSI_DIRECTORY];

    public function __construct(
        private CalonKepalaSekolah $calonKepalaSekolah,
        private CalonPembinaKesiswaan $calonPembinaKesiswaan,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function simpan(User $pelaku, array $data): PengaturanSekolah
    {
        if (! $pelaku->isSuperAdmin()) {
            throw new AuthorizationException('Hanya super admin yang boleh mengubah pengaturan sekolah.');
        }

        $validated = $this->validate($data, $this->settings());

        return DB::transaction(function () use ($pelaku, $validated): PengaturanSekolah {
            $settings = $this->settings();
            $before = $this->snapshot($settings);

            $settings->fill([
                ...$validated,
                'jenjang' => filled($validated['jenjang']) ? Jenjang::from($validated['jenjang']) : null,
                'zona_waktu' => $validated['zona_waktu'] === null ? $settings->zona_waktu : ZonaWaktu::from($validated['zona_waktu']),
            ]);
            $settings->save();
            DB::afterCommit(fn () => $this->terapkanZonaWaktu());

            $after = $this->snapshot($settings);
            $changed = array_filter($after, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH);

            if ($changed !== []) {
                activity(self::LOG_NAME)
                    ->causedBy($pelaku)
                    ->event(AksiPengaturan::SekolahDiubah->value)
                    ->withChanges(['attributes' => $changed, 'old' => array_intersect_key($before, $changed)])
                    ->log(AksiPengaturan::SekolahDiubah->label());
            }

            foreach (self::FOLDER_LOGO as $field => $folder) {
                $oldLogo = $before[$field];

                if (is_string($oldLogo) && $oldLogo !== $after[$field] && $this->isInLogoDirectory($oldLogo, $folder)) {
                    DB::afterCommit(fn () => Storage::disk(self::LOGO_DISK)->delete($oldLogo));
                }
            }

            return $settings;
        });
    }

    /**
     * Kepala sekolah yang boleh dipilih: guru berstatus aktif, urut nama,
     * sebagai id => nama lengkap bergelar. Kepala sekolah tersimpan yang
     * bukan guru ikut di depan supaya isian lain tetap bisa disimpan tanpa
     * menggantinya; bertanda "(tidak aktif)" hanya kalau PTK-nya nonaktif.
     *
     * @return array<int, string>
     */
    public function opsiKepalaSekolah(): array
    {
        $pilihan = $this->calonKepalaSekolah->pilihan();
        $tersimpan = $this->settings()->kepala_sekolah_ptk_id;

        if ($tersimpan === null || array_key_exists($tersimpan, $pilihan)) {
            return $pilihan;
        }

        $nama = $this->calonKepalaSekolah->namaLengkap($tersimpan);

        if ($nama === null) {
            return $pilihan;
        }

        $label = $this->calonKepalaSekolah->aktif($tersimpan) ? $nama : "{$nama} (tidak aktif)";

        return [$tersimpan => $label] + $pilihan;
    }

    /**
     * Pembina Kesiswaan yang boleh dipilih: guru berstatus aktif, urut nama,
     * sebagai id => nama lengkap bergelar. Pembina tersimpan yang sudah
     * tidak aktif ikut di depan dengan tanda "(tidak aktif)", supaya isian
     * lain tetap bisa disimpan tanpa menggantinya.
     *
     * @return array<int, string>
     */
    public function opsiPembinaKesiswaan(): array
    {
        $pilihan = $this->calonPembinaKesiswaan->pilihan();
        $tersimpan = $this->settings()->pembina_kesiswaan_ptk_id;

        if ($tersimpan === null || array_key_exists($tersimpan, $pilihan)) {
            return $pilihan;
        }

        $nama = $this->calonPembinaKesiswaan->namaLengkap($tersimpan);

        return $nama === null ? $pilihan : [$tersimpan => "{$nama} (tidak aktif)"] + $pilihan;
    }

    /**
     * Apakah kepala sekolah tersimpan bukan guru aktif (nonaktif, tendik,
     * atau datanya hilang), untuk peringatan di layar. Kosong berarti
     * tidak ada yang diperingatkan.
     */
    public function kepalaSekolahBukanGuruAktif(): bool
    {
        $tersimpan = $this->settings()->kepala_sekolah_ptk_id;

        return $tersimpan !== null && ! $this->calonKepalaSekolah->guruAktif($tersimpan);
    }

    /**
     * Apakah kepala sekolah tersimpan sudah tidak aktif (PTK nonaktif atau
     * datanya hilang; tendik aktif tidak dihitung), untuk peringatan di form
     * Pengaturan Sekolah. Sama dengan syarat cetak dokumen.
     */
    public function kepalaSekolahTidakAktif(): bool
    {
        $tersimpan = $this->settings()->kepala_sekolah_ptk_id;

        return $tersimpan !== null && ! $this->calonKepalaSekolah->aktif($tersimpan);
    }

    /**
     * The school name for the panel brand, or null to fall back to APP_NAME.
     */
    public function namaPanel(): ?string
    {
        return $this->readSafely(fn (PengaturanSekolah $settings): ?string => filled($settings->nama_sekolah) ? $settings->nama_sekolah : null);
    }

    public function urlLogo(): ?string
    {
        return $this->readSafely(fn (PengaturanSekolah $settings): ?string => filled($settings->logo)
            ? Storage::disk(self::LOGO_DISK)->url($settings->logo)
            : null);
    }

    /**
     * Make the school's time zone the application's: config app.timezone
     * (Carbon's now() and today(), the scheduler) and PHP's default zone.
     * Called at boot (AppServiceProvider) and after a save. Before the
     * settings table or the zone setting exists, the configured
     * APP_TIMEZONE stays.
     */
    public function terapkanZonaWaktu(): void
    {
        $zona = $this->readSafely(fn (PengaturanSekolah $settings): ZonaWaktu => $settings->zona_waktu);

        if ($zona === null) {
            return;
        }

        config(['app.timezone' => $zona->value]);
        date_default_timezone_set($zona->value);
    }

    /**
     * Memeriksa isian; kop_instansi dipangkas dan baris kosongnya dibuang
     * sebelum diperiksa.
     *
     * @param  array<string, mixed>  $data
     * @return array{nama_sekolah: string, npsn: ?string, jenjang: ?string, alamat: ?string, telepon: ?string, email: ?string, logo: ?string, zona_waktu: ?string, kepala_sekolah_ptk_id: ?int, pembina_kesiswaan_ptk_id: ?int, tempat_tanda_tangan: ?string, kop_instansi: list<string>, logo_instansi: ?string}
     */
    private function validate(array $data, PengaturanSekolah $current): array
    {
        $data = array_intersect_key($data, array_flip(self::FIELDS));

        if (is_array($data['kop_instansi'] ?? null)) {
            $data['kop_instansi'] = array_values(array_filter(
                array_map(fn (mixed $baris): mixed => is_string($baris) ? trim($baris) : $baris, $data['kop_instansi']),
                fn (mixed $baris): bool => $baris !== '' && $baris !== null,
            ));
        }

        /** @var array{nama_sekolah: string, npsn?: ?string, jenjang?: ?string, alamat?: ?string, telepon?: ?string, email?: ?string, logo?: ?string, zona_waktu?: string, kepala_sekolah_ptk_id?: mixed, pembina_kesiswaan_ptk_id?: mixed, tempat_tanda_tangan?: ?string, kop_instansi?: ?list<string>, logo_instansi?: ?string} $validated */
        $validated = Validator::make($data, [
            'zona_waktu' => ['sometimes', 'required', 'string', Rule::enum(ZonaWaktu::class)],
            'nama_sekolah' => ['required', 'string', 'max:255'],
            'npsn' => ['nullable', 'string', 'regex:/^\d{8}$/'],
            'jenjang' => ['nullable', Rule::enum(Jenjang::class)],
            'alamat' => ['nullable', 'string', 'max:1000'],
            'telepon' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'logo' => ['nullable', 'string', 'max:255', $this->aturanLogo($current->logo, self::LOGO_DIRECTORY, 'Logo tidak valid.')],
            'logo_instansi' => ['nullable', 'string', 'max:255', $this->aturanLogo($current->logo_instansi, self::LOGO_INSTANSI_DIRECTORY, 'Logo instansi tidak valid.')],
            'kepala_sekolah_ptk_id' => ['nullable', function (string $attribute, mixed $value, Closure $fail) use ($current): void {
                $angka = is_int($value) || (is_string($value) && ctype_digit($value));

                if ($angka && (int) $value === $current->kepala_sekolah_ptk_id) {
                    return;
                }

                if (! $angka || ! $this->calonKepalaSekolah->guruAktif((int) $value)) {
                    $fail('Kepala sekolah harus guru yang berstatus aktif.');
                }
            }],
            'pembina_kesiswaan_ptk_id' => ['nullable', function (string $attribute, mixed $value, Closure $fail) use ($current): void {
                $angka = is_int($value) || (is_string($value) && ctype_digit($value));

                if ($angka && (int) $value === $current->pembina_kesiswaan_ptk_id) {
                    return;
                }

                if (! $angka || ! $this->calonPembinaKesiswaan->aktif((int) $value)) {
                    $fail('Pembina kesiswaan harus guru yang berstatus aktif.');
                }
            }],
            'tempat_tanda_tangan' => ['nullable', 'string', 'max:100'],
            'kop_instansi' => ['nullable', 'array', 'list', 'max:'.self::BARIS_KOP_MAKS],
            'kop_instansi.*' => ['string', 'max:150'],
        ], [
            'npsn.regex' => 'NPSN harus terdiri dari tepat 8 digit angka.',
            'kop_instansi.array' => 'Kop harus berupa daftar baris.',
            'kop_instansi.list' => 'Kop harus berupa daftar baris.',
            'kop_instansi.max' => 'Kop paling banyak '.self::BARIS_KOP_MAKS.' baris.',
            'kop_instansi.*.string' => 'Setiap baris kop harus berupa teks.',
            'kop_instansi.*.max' => 'Setiap baris kop paling banyak 150 huruf.',
        ], [
            'nama_sekolah' => 'nama sekolah',
            'npsn' => 'NPSN',
            'tempat_tanda_tangan' => 'tempat tanda tangan',
        ])->validate();

        return [
            'nama_sekolah' => $validated['nama_sekolah'],
            'npsn' => $validated['npsn'] ?? null,
            'jenjang' => $validated['jenjang'] ?? null,
            'alamat' => $validated['alamat'] ?? null,
            'telepon' => $validated['telepon'] ?? null,
            'email' => $validated['email'] ?? null,
            'logo' => $validated['logo'] ?? null,
            'zona_waktu' => $validated['zona_waktu'] ?? null,
            'kepala_sekolah_ptk_id' => isset($validated['kepala_sekolah_ptk_id']) ? (int) $validated['kepala_sekolah_ptk_id'] : null,
            'pembina_kesiswaan_ptk_id' => isset($validated['pembina_kesiswaan_ptk_id']) ? (int) $validated['pembina_kesiswaan_ptk_id'] : null,
            'tempat_tanda_tangan' => $validated['tempat_tanda_tangan'] ?? null,
            'kop_instansi' => $validated['kop_instansi'] ?? [],
            'logo_instansi' => $validated['logo_instansi'] ?? null,
        ];
    }

    /**
     * Aturan path logo: sama dengan yang tersimpan, atau ada di $folder dan
     * filenya ada di disk. State Livewire bisa dimanipulasi, jadi FileUpload
     * di form bukan bukti unggahan.
     */
    private function aturanLogo(?string $tersimpan, string $folder, string $pesan): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($tersimpan, $folder, $pesan): void {
            if ($value !== $tersimpan && ! ($this->isInLogoDirectory((string) $value, $folder) && Storage::disk(self::LOGO_DISK)->exists((string) $value))) {
                $fail($pesan);
            }
        };
    }

    private function isInLogoDirectory(string $path, string $folder): bool
    {
        return str_starts_with($path, $folder.'/')
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\');
    }

    /**
     * Plain values (enums as their value) for comparing and logging.
     *
     * @return array<string, scalar|list<string>|null>
     */
    private function snapshot(PengaturanSekolah $settings): array
    {
        $values = [];

        foreach (self::FIELDS as $field) {
            $value = $settings->{$field};
            $values[$field] = $value instanceof BackedEnum ? $value->value : $value;
        }

        return $values;
    }

    /**
     * @template T
     *
     * @param  callable(PengaturanSekolah): T  $read
     * @return T|null
     */
    private function readSafely(callable $read): mixed
    {
        try {
            return $read($this->settings());
        } catch (QueryException|MissingSettings) {
            return null;
        }
    }

    private function settings(): PengaturanSekolah
    {
        return app(PengaturanSekolah::class);
    }
}
