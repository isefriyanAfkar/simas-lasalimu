<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\BuktiPermohonan;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Siswa;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Bukti permohonan (opsional): berkas yang sudah diunggah layar ke disk
 * privat diperiksa Service sebelum dipakai. Hari ini Senin 7 Desember 2026
 * pukul 07.10; Sari wali kelas X-A.
 */
class PermohonanBuktiTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private const string FOLDER = 'bukti-permohonan/2026';

    private User $wali;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        Storage::fake('local');

        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
        $this->wali = $this->sari->user;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function berkasSah(): array
    {
        return [
            'png' => ['bukti.png', (string) base64_decode(self::PNG)],
            'jpeg' => ['bukti.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9"],
            'pdf' => ['bukti.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << >>\n%%EOF\n"],
        ];
    }

    #[DataProvider('berkasSah')]
    public function test_bukti_jpg_png_dan_pdf_disimpan_di_permohonan(string $nama, string $isi): void
    {
        $path = $this->unggah($nama, $isi);

        $permohonan = $this->catat($this->andi, ['bukti' => $path]);

        $this->assertSame($path, $permohonan->bukti_path);
        $this->assertSame($path, PermohonanPresensi::query()->sole()->bukti_path);
    }

    public function test_bukti_tidak_wajib(): void
    {
        $this->assertNull($this->catat($this->andi)->bukti_path);
        $this->assertNull($this->catat($this->budi, ['bukti' => null])->bukti_path);
        $this->assertNull($this->catat($this->citra, ['bukti' => ''])->bukti_path);
    }

    public function test_bukti_tepat_lima_mb_diterima_dan_lebih_satu_byte_ditolak(): void
    {
        $png = (string) base64_decode(self::PNG);
        $pas = $this->unggah('pas.png', $png.str_repeat("\0", 5 * 1024 * 1024 - strlen($png)));
        $lebih = $this->unggah('lebih.png', $png.str_repeat("\0", 5 * 1024 * 1024 - strlen($png) + 1));

        $this->assertSame($pas, $this->catat($this->andi, ['bukti' => $pas])->bukti_path);
        $this->assertDitolak($this->budi, $lebih);
    }

    /**
     * Isi berkas yang menentukan jenisnya, bukan ekstensinya.
     *
     * @return array<string, array{string, string}>
     */
    public static function berkasTidakSah(): array
    {
        return [
            'html bernama png' => ['palsu.png', '<html><script>alert(1)</script></html>'],
            'teks bernama pdf' => ['palsu.pdf', 'surat keterangan dokter'],
            'svg' => ['gambar.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
            'heic iphone' => ['foto.jpg', "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\0", 64)],
            'berkas kosong' => ['kosong.png', ''],
        ];
    }

    #[DataProvider('berkasTidakSah')]
    public function test_isi_selain_jpg_png_pdf_ditolak_dengan_petunjuk_heic(string $nama, string $isi): void
    {
        $this->assertDitolak($this->andi, $this->unggah($nama, $isi));
    }

    public function test_path_di_luar_folder_bukti_atau_berkas_yang_tidak_ada_ditolak(): void
    {
        $png = (string) base64_decode(self::PNG);
        Storage::disk('local')->put('pindaian-surat-masuk/2026/lain.png', $png);
        Storage::disk('local')->put(self::FOLDER.'/dalam/lain.png', $png);
        Storage::disk('local')->put('rahasia.png', $png);

        foreach ([
            'pindaian-surat-masuk/2026/lain.png',
            self::FOLDER.'/dalam/lain.png',
            self::FOLDER.'/../../rahasia.png',
            'bukti-permohonan/abc/lain.png',
            self::FOLDER.'/tidak-ada.png',
        ] as $path) {
            $this->assertDitolak($this->andi, $path);
        }
    }

    public function test_bukti_milik_permohonan_lain_tidak_bisa_ditempelkan_lagi(): void
    {
        $path = $this->unggah('surat.png', (string) base64_decode(self::PNG));
        $this->catat($this->andi, ['bukti' => $path]);

        $this->assertDitolak($this->budi, $path);
    }

    public function test_unggahan_yang_tidak_dipakai_bisa_dibuang_dan_yang_dipakai_tidak(): void
    {
        $dipakai = $this->unggah('dipakai.png', (string) base64_decode(self::PNG));
        $yatim = $this->unggah('yatim.png', (string) base64_decode(self::PNG));
        Storage::disk('local')->put('rahasia.png', 'isi');
        $this->catat($this->andi, ['bukti' => $dipakai]);

        $bukti = app(BuktiPermohonan::class);
        $bukti->buangTakTerpakai($dipakai);
        $bukti->buangTakTerpakai($yatim);
        $bukti->buangTakTerpakai('rahasia.png');
        $bukti->buangTakTerpakai(null);

        Storage::disk('local')->assertExists($dipakai);
        Storage::disk('local')->assertMissing($yatim);
        Storage::disk('local')->assertExists('rahasia.png');
    }

    public function test_folder_unggahan_per_tahun_ada_di_disk_privat(): void
    {
        $this->assertSame('bukti-permohonan/2026', app(BuktiPermohonan::class)->folderUntukTahun(2026));
        $this->assertSame(storage_path('app/private'), config('filesystems.disks.'.BuktiPermohonan::DISK.'.root'));
    }

    private function unggah(string $nama, string $isi): string
    {
        $path = self::FOLDER.'/'.$nama;
        Storage::disk('local')->put($path, $isi);

        return $path;
    }

    /**
     * @param  array<string, mixed>  $tambahan
     */
    private function catat(Siswa $siswa, array $tambahan = []): PermohonanPresensi
    {
        return app(PermohonanPresensiService::class)->catat($this->wali, [
            'siswa_id' => $siswa->id,
            'jenis' => 'sakit',
            'tanggal_mulai' => '2026-12-07',
            'tanggal_selesai' => '2026-12-07',
            'alasan' => 'Demam',
            ...$tambahan,
        ]);
    }

    /**
     * Ditolak di kolom bukti, dan tidak ada apa pun yang tersimpan.
     */
    private function assertDitolak(Siswa $siswa, string $path): void
    {
        $sebelum = [PermohonanPresensi::query()->count(), PresensiHarian::query()->count()];

        try {
            $this->catat($siswa, ['bukti' => $path]);
            $this->fail("Bukti {$path} seharusnya ditolak.");
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['bukti' => ['Bukti tidak valid. Unggah JPG, PNG, atau PDF paling besar 5 MB. Foto HEIC dari iPhone tidak diterima: ubah Pengaturan > Kamera > Format ke "Paling Kompatibel", atau kirim tangkapan layarnya.']],
                $exception->errors(),
            );
        }

        $this->assertSame($sebelum, [PermohonanPresensi::query()->count(), PresensiHarian::query()->count()]);
    }
}
