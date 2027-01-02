<?php

namespace Tests\Feature\Domains\HalamanDepan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PemrosesFoto;
use App\Domains\Foundation\Settings\PengaturanHalamanDepan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\HalamanDepan\Services\FotoHalamanDepan;
use App\Domains\HalamanDepan\Services\PengaturanHalamanDepanService;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Foto halaman depan: diproses ulang tanpa metadata ke folder halaman-depan
 * di disk public, foto lama dihapus hanya sesudah simpan berhasil, dan path
 * kiriman form tidak dipercaya.
 */
class FotoHalamanDepanTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed(PeranDanIzinSeeder::class);
        $this->operator = User::factory()->operator()->create();
    }

    public function test_foto_disimpan_sebagai_jpeg_kecil_tanpa_metadata_lokasi(): void
    {
        $masuk = $this->jpeg(2000, 1000, denganGps: true);
        $this->assertArrayHasKey('GPSLatitude', exif_read_data('data://image/jpeg;base64,'.base64_encode($masuk)), 'fixture');

        $this->simpan(['slide1_judul' => 'Judul', 'slide1_foto' => $this->unggahan($masuk), 'slide1_foto_keterangan' => 'Gedung sekolah']);

        $path = (string) $this->pengaturan()->slide1_foto;
        $this->assertMatchesRegularExpression('#\Ahalaman-depan/[0-9a-f-]{36}\.jpg\z#', $path);
        $this->assertSame([$path], Storage::disk('public')->allFiles());

        $isi = (string) Storage::disk('public')->get($path);
        $this->assertSame([1280, 640], array_slice((array) getimagesizefromstring($isi), 0, 2));
        $this->assertStringNotContainsString('Exif', $isi);
        $this->assertArrayNotHasKey('GPSLatitude', (array) @exif_read_data('data://image/jpeg;base64,'.base64_encode($isi)));
    }

    public function test_ganti_foto_menghapus_yang_lama_dan_isian_yang_tidak_berubah_tetap(): void
    {
        $lama = $this->pasang('slide2_foto');

        $this->simpan(['slide2_foto' => $lama, 'slide2_judul' => 'Judul baru']);
        $this->assertSame($lama, $this->pengaturan()->slide2_foto);
        Storage::disk('public')->assertExists($lama);

        $this->simpan(['slide2_foto' => $this->unggahan($this->jpeg(100, 50))]);

        $baru = (string) $this->pengaturan()->slide2_foto;
        $this->assertNotSame($lama, $baru);
        $this->assertSame([$baru], Storage::disk('public')->allFiles());
        $this->assertSame('diganti', Activity::query()->latest('id')->firstOrFail()->attribute_changes['attributes']['Foto slide 2']);
    }

    public function test_hapus_foto_menghapus_berkasnya(): void
    {
        $this->pasang('pendaftaran_foto');

        $this->simpan(['pendaftaran_foto' => null]);

        $this->assertNull($this->pengaturan()->pendaftaran_foto);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame('dihapus', Activity::query()->latest('id')->firstOrFail()->attribute_changes['attributes']['Foto pendaftaran']);
    }

    public function test_gagal_menyimpan_tidak_meninggalkan_berkas_baru_dan_foto_lama_tetap(): void
    {
        $lama = $this->pasang('slide1_foto');
        Activity::creating(fn (): never => throw new RuntimeException('log gagal'));

        try {
            $this->simpan(['slide1_foto' => $this->unggahan($this->jpeg(100, 50))]);
            $this->fail('Seharusnya gagal.');
        } catch (RuntimeException $galat) {
            $this->assertSame('log gagal', $galat->getMessage());
        }

        $this->assertSame($lama, $this->pengaturan()->slide1_foto);
        $this->assertSame([$lama], Storage::disk('public')->allFiles());
    }

    public function test_gagal_menghapus_foto_lama_tidak_menghilangkan_foto_baru(): void
    {
        $lama = $this->pasang('slide1_foto');
        $tiruan = Mockery::mock(FotoHalamanDepan::class, [app(PemrosesFoto::class)])->makePartial();
        $tiruan->shouldReceive('hapus')->with($lama)->once()->andThrow(new RuntimeException('tidak bisa dihapus'));
        $this->app->instance(FotoHalamanDepan::class, $tiruan);
        Exceptions::fake();

        $this->simpan(['slide1_foto' => $this->unggahan($this->jpeg(100, 50))]);

        $baru = (string) $this->pengaturan()->slide1_foto;
        $this->assertNotSame($lama, $baru);
        Storage::disk('public')->assertExists($baru);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_foto_kedua_yang_rusak_membatalkan_foto_pertama(): void
    {
        $this->assertDitolak([
            'slide1_judul' => 'Satu', 'slide1_foto' => $this->unggahan($this->jpeg(100, 50)), 'slide1_foto_keterangan' => 'Satu',
            'slide2_judul' => 'Dua', 'slide2_foto' => $this->unggahan('bukan foto'), 'slide2_foto_keterangan' => 'Dua',
        ], 'slide2_foto', 'Foto harus berupa JPG, PNG, atau WebP.');

        $this->assertNull($this->pengaturan()->slide1_foto);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * @return array<string, array{int, int, string}>
     */
    public static function resolusi(): array
    {
        return [
            // Tepat 25 MP lolos pemeriksaan resolusi, lalu ditolak karena berkas uji ini tanpa data gambar.
            'tepat 25 MP' => [5000, 5000, 'Foto tidak bisa dibaca. Ambil atau pilih foto lagi.'],
            'di atas 25 MP' => [5001, 5000, 'Resolusi foto terlalu besar. Paling besar 25 megapiksel. Perkecil foto itu atau turunkan resolusi kamera.'],
        ];
    }

    #[DataProvider('resolusi')]
    public function test_resolusi_paling_besar_25_megapiksel(int $lebar, int $tinggi, string $pesan): void
    {
        $ihdr = 'IHDR'.pack('NNCCCCC', $lebar, $tinggi, 8, 2, 0, 0, 0);
        $kepalaPng = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));

        $this->assertDitolak(['sambutan_foto' => $this->unggahan($kepalaPng)], 'sambutan_foto', $pesan);
    }

    public function test_berkas_lebih_dari_15_mb_ditolak(): void
    {
        $this->assertDitolak(['sambutan_foto' => UploadedFile::fake()->create('besar.jpg', 15 * 1024 + 1)], 'sambutan_foto', 'Foto terlalu besar. Batasnya 15 MB.');
    }

    public function test_foto_baru_menuntut_judul_slide_dan_keterangan(): void
    {
        $this->assertDitolak(['slide1_foto' => $this->unggahan($this->jpeg(100, 50)), 'slide1_foto_keterangan' => 'Gedung'], 'slide1_judul');
        $this->assertDitolak(['slide1_foto' => $this->unggahan($this->jpeg(100, 50)), 'slide1_judul' => 'Judul'], 'slide1_foto_keterangan');
        $this->assertDitolak(['pendaftaran_foto' => $this->unggahan($this->jpeg(100, 50))], 'pendaftaran_foto_keterangan');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function pathBuatan(): array
    {
        return [
            'naik folder' => ['halaman-depan/../logo-sekolah/logo.png'],
            'folder lain' => ['logo-sekolah/logo.png'],
            'milik slide lain' => ['MILIK_SLIDE_2'],
            'bukan teks' => [['halaman-depan/a.jpg']],
        ];
    }

    #[DataProvider('pathBuatan')]
    public function test_path_buatan_ditolak_dan_berkas_tidak_tersentuh(mixed $path): void
    {
        Storage::disk('public')->put('logo-sekolah/logo.png', 'logo');
        $lain = $this->pasang('slide2_foto');
        $lama = $this->pasang('slide1_foto');

        $this->assertDitolak(['slide1_foto' => $path === 'MILIK_SLIDE_2' ? $lain : $path], 'slide1_foto');

        $this->assertSame($lama, $this->pengaturan()->slide1_foto);
        Storage::disk('public')->assertExists([$lama, $lain, 'logo-sekolah/logo.png']);
    }

    public function test_path_foto_yang_sudah_diganti_orang_lain_ditolak(): void
    {
        $dibukaOperatorPertama = $this->pasang('slide1_foto');
        $this->simpan(['slide1_foto' => $this->unggahan($this->jpeg(100, 50))]);

        $this->assertDitolak(['slide1_foto' => $dibukaOperatorPertama], 'slide1_foto', 'Foto ini sudah berubah. Muat ulang halaman lalu ulangi.');
    }

    public function test_foto_sambutan_baru_mengingat_kepala_sekolah(): void
    {
        $kepala = Ptk::factory()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $kepala->getKey();
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->simpan(['sambutan_foto' => $this->unggahan($this->jpeg(100, 50))]);

        $this->assertSame((int) $kepala->getKey(), $this->pengaturan()->sambutan_foto_kepsek_ptk_id);
        $this->assertSame($this->pengaturan()->sambutan_foto, app(PengaturanHalamanDepanService::class)->sambutan()['foto']);
    }

    public function test_baris_pengaturan_dikunci_selama_menyimpan(): void
    {
        $kueri = [];
        DB::listen(function ($kejadian) use (&$kueri): void {
            $kueri[] = strtolower($kejadian->sql);
        });

        $this->simpan(['slide1_judul' => 'Judul']);

        $this->assertNotEmpty(array_filter($kueri, fn (string $sql): bool => str_contains($sql, '`settings`') && str_contains($sql, 'for update')));
    }

    private function pasang(string $isian): string
    {
        $slide = substr($isian, 0, 6);
        $this->simpan([
            $isian => $this->unggahan($this->jpeg(100, 50)),
            str_replace('_foto', '_foto_keterangan', $isian) => 'Keterangan',
        ] + (str_starts_with($isian, 'slide') ? ["{$slide}_judul" => 'Judul'] : []));

        return (string) $this->pengaturan()->{$isian};
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function simpan(array $data): void
    {
        app(PengaturanHalamanDepanService::class)->simpan($this->operator, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertDitolak(array $data, string $isian, ?string $pesan = null): void
    {
        try {
            $this->simpan($data);
            $this->fail("Seharusnya ditolak di {$isian}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($isian, $exception->errors(), (string) json_encode($exception->errors()));

            if ($pesan !== null) {
                $this->assertSame([$pesan], $exception->errors()[$isian]);
            }
        }
    }

    private function pengaturan(): PengaturanHalamanDepan
    {
        return app(PengaturanHalamanDepan::class)->refresh();
    }

    private function unggahan(string $isi): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('foto.jpg', $isi);
    }

    private function jpeg(int $lebar, int $tinggi, bool $denganGps = false): string
    {
        $gambar = imagecreatetruecolor($lebar, $tinggi);
        ob_start();
        imagejpeg($gambar);
        $jpeg = (string) ob_get_clean();

        if (! $denganGps) {
            return $jpeg;
        }

        // EXIF berisi penunjuk GPS dengan satu isian: lintang 5° 30'.
        $tiff = 'II'.pack('v', 42).pack('V', 8)
            .pack('v', 1).pack('vvVV', 0x8825, 4, 1, 26).pack('V', 0)
            .pack('v', 1).pack('vvVV', 0x0002, 5, 3, 44).pack('V', 0)
            .pack('VVVVVV', 5, 1, 30, 1, 0, 1);
        $app1 = "Exif\0\0".$tiff;

        return "\xFF\xD8\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
    }
}
