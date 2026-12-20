<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Models\Ebook;
use App\Domains\Perpustakaan\Services\EbookService;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * P-24 (tautan e-book http atau https, hapus permanen dicatat di log),
 * hanya oleh Petugas Perpustakaan (P-1).
 */
class EbookServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_petugas_menambah_ebook_dengan_url_https(): void
    {
        $mapel = MataPelajaran::factory()->create();

        $ebook = $this->service()->tambah($this->petugas(), [
            'judul' => '  Buku Siswa IPA  ',
            'url' => 'https://buku.kemdikbud.go.id/ipa-7.pdf',
            'mata_pelajaran_id' => $mapel->getKey(),
            'tingkat' => Tingkat::VII->value,
        ]);

        $this->assertSame('Buku Siswa IPA', $ebook->judul);
        $this->assertSame('https://buku.kemdikbud.go.id/ipa-7.pdf', $ebook->url);
        $this->assertSame(Tingkat::VII, $ebook->tingkat);
        $this->assertTrue($ebook->aktif);
        $this->assertDatabaseHas('ebook', ['judul' => 'Buku Siswa IPA']);
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::EbookDitambah->value)->count());
    }

    public function test_url_http_diterima(): void
    {
        $ebook = $this->service()->tambah($this->petugas(), ['judul' => 'Lama', 'url' => 'http://contoh.test/a']);

        $this->assertSame('http://contoh.test/a', $ebook->url);
    }

    public function test_url_bukan_http_atau_https_ditolak(): void
    {
        $kasus = [
            'javascript' => 'javascript:alert(1)',
            'data' => 'data:text/html;base64,PHNjcmlwdD4=',
            'file' => 'file:///C:/rahasia.pdf',
            'ftp' => 'ftp://contoh.test/a.pdf',
            'tanpa skema' => 'buku.kemdikbud.go.id/a.pdf',
            'kosong' => '  ',
        ];

        foreach ($kasus as $nama => $url) {
            try {
                $this->service()->tambah($this->petugas(), ['judul' => 'X', 'url' => $url]);
                $this->fail("URL {$nama} seharusnya ditolak.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('url', $exception->errors(), $nama);
            }
        }

        $this->assertSame(0, Ebook::query()->count());
    }

    public function test_judul_wajib_dan_mapel_nonaktif_ditolak(): void
    {
        $mapelNonaktif = MataPelajaran::factory()->nonaktif()->create();

        foreach ([
            ['judul' => ' ', 'url' => 'https://contoh.test/a'],
            ['judul' => 'X', 'url' => 'https://contoh.test/a', 'mata_pelajaran_id' => $mapelNonaktif->getKey()],
            ['judul' => 'X', 'url' => 'https://contoh.test/a', 'tingkat' => 99],
        ] as $isian) {
            try {
                $this->service()->tambah($this->petugas(), $isian);
                $this->fail('Isian seharusnya ditolak.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Ebook::query()->count());
    }

    public function test_ubah_mencatat_log_hanya_bila_ada_perubahan(): void
    {
        $ebook = Ebook::factory()->create(['judul' => 'Lama', 'url' => 'https://contoh.test/a']);
        $petugas = $this->petugas();

        $this->service()->ubah($petugas, $ebook, ['judul' => 'Lama', 'url' => 'https://contoh.test/a']);
        $this->assertSame(0, Activity::query()->where('event', AksiPerpustakaan::EbookDiubah->value)->count());

        $this->service()->ubah($petugas, $ebook, ['judul' => 'Baru', 'url' => 'https://contoh.test/b']);

        $ebook->refresh();
        $this->assertSame('Baru', $ebook->judul);
        $this->assertSame('https://contoh.test/b', $ebook->url);
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::EbookDiubah->value)->count());
    }

    public function test_ubah_menolak_url_tidak_sah(): void
    {
        $ebook = Ebook::factory()->create(['url' => 'https://contoh.test/a']);

        $this->expectException(ValidationException::class);

        try {
            $this->service()->ubah($this->petugas(), $ebook, ['judul' => 'X', 'url' => 'javascript:alert(1)']);
        } finally {
            $this->assertSame('https://contoh.test/a', $ebook->refresh()->url);
        }
    }

    public function test_nonaktifkan_dan_aktifkan_dicatat(): void
    {
        $ebook = Ebook::factory()->create();
        $petugas = $this->petugas();

        $this->service()->nonaktifkan($petugas, $ebook);
        $this->assertFalse($ebook->refresh()->aktif);
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::EbookDinonaktifkan->value)->count());

        $this->service()->nonaktifkan($petugas, $ebook);
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::EbookDinonaktifkan->value)->count());

        $this->service()->aktifkan($petugas, $ebook);
        $this->assertTrue($ebook->refresh()->aktif);
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::EbookDiaktifkan->value)->count());
    }

    public function test_hapus_permanen_dicatat_di_log(): void
    {
        $ebook = Ebook::factory()->create(['judul' => 'Hapus Saya']);

        $this->service()->hapus($this->petugas(), $ebook);

        $this->assertDatabaseMissing('ebook', ['judul' => 'Hapus Saya']);
        $log = Activity::query()->where('event', AksiPerpustakaan::EbookDihapus->value)->firstOrFail();
        $this->assertSame('Hapus Saya', $log->attribute_changes['old']['judul']);
    }

    public function test_bukan_petugas_ditolak_di_semua_aksi(): void
    {
        $this->petugas();
        $ebook = Ebook::factory()->create();
        $biasa = Ptk::factory()->create()->user;
        $operator = User::factory()->create()->assignRole('operator');

        foreach ([$biasa, $operator] as $pelaku) {
            foreach ([
                fn () => $this->service()->tambah($pelaku, ['judul' => 'X', 'url' => 'https://contoh.test/a']),
                fn () => $this->service()->ubah($pelaku, $ebook, ['judul' => 'Y', 'url' => 'https://contoh.test/a']),
                fn () => $this->service()->nonaktifkan($pelaku, $ebook),
                fn () => $this->service()->aktifkan($pelaku, $ebook),
                fn () => $this->service()->hapus($pelaku, $ebook),
            ] as $aksi) {
                try {
                    $aksi();
                    $this->fail('Aksi seharusnya ditolak.');
                } catch (AuthorizationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        $this->assertSame(1, Ebook::query()->count());
        $this->assertNotSame('Y', $ebook->refresh()->judul);
    }

    private function service(): EbookService
    {
        return app(EbookService::class);
    }

    private function petugas(): User
    {
        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [...$pengaturan->petugas_ptk_ids, (int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        return $tendik->user;
    }
}
