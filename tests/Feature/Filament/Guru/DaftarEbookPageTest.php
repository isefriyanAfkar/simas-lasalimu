<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Models\Ebook;
use App\Filament\Guru\Pages\Perpustakaan\DaftarEbook;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Layar Daftar E-book di panel guru (/guru/daftar-ebook): siapa yang
 * membukanya dan baris yang terbentuk atau berubah sesudah aksi di layar.
 * Aturan tautan diuji di EbookServiceTest.
 */
class DaftarEbookPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('guru');

        $this->petugas = Ptk::factory()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $this->petugas->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
    }

    private function halaman(?User $akun = null): Testable
    {
        Filament::setCurrentPanel('guru');
        $this->actingAs($akun ?? $this->petugas->user);

        return Livewire::test(DaftarEbook::class);
    }

    public function test_halaman_bertanda_perpustakaan_saja(): void
    {
        $this->assertTrue(is_subclass_of(DaftarEbook::class, TerbukaBagiPetugasPerpustakaan::class));
        $this->assertFalse(is_subclass_of(DaftarEbook::class, TerbukaBagiPetugasPersuratan::class));
    }

    public function test_petugas_membuka_halaman_dan_guru_biasa_ditolak(): void
    {
        $this->actingAs($this->petugas->user);
        $this->assertTrue(DaftarEbook::canAccess());
        $this->get(DaftarEbook::getUrl(panel: 'guru'))->assertOk();

        $this->actingAs(Ptk::factory()->create()->user);
        $this->assertFalse(DaftarEbook::canAccess());
        $this->assertFalse(DaftarEbook::shouldRegisterNavigation());
        $this->get(DaftarEbook::getUrl(panel: 'guru'))->assertForbidden();
    }

    public function test_daftar_memuat_ebook(): void
    {
        $ebook = Ebook::factory()->create(['judul' => 'IPA Kelas VII']);

        $this->halaman()->assertCanSeeTableRecords([$ebook]);
    }

    public function test_aksi_tambah_membuat_ebook_lewat_service(): void
    {
        $this->halaman()
            ->callAction('tambah', ['judul' => 'Sejarah Indonesia', 'url' => 'https://contoh.test/sejarah.pdf'])
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('ebook', ['judul' => 'Sejarah Indonesia', 'url' => 'https://contoh.test/sejarah.pdf']);
    }

    public function test_url_tidak_sah_menampilkan_galat_service_di_kolom(): void
    {
        $this->halaman()
            ->callAction('tambah', ['judul' => 'Jahat', 'url' => 'javascript:alert(1)'])
            ->assertHasFormErrors(['url']);

        $this->assertSame(0, Ebook::query()->count());
    }

    public function test_aksi_ubah_nonaktifkan_aktifkan_dan_hapus(): void
    {
        $ebook = Ebook::factory()->create(['judul' => 'Lama', 'url' => 'https://contoh.test/a']);

        $this->halaman()->callAction(TestAction::make('ubah')->table($ebook), ['judul' => 'Baru', 'url' => 'https://contoh.test/b']);
        $this->assertSame('Baru', $ebook->refresh()->judul);

        $this->halaman()->callAction(TestAction::make('nonaktifkan')->table($ebook));
        $this->assertFalse($ebook->refresh()->aktif);

        $this->halaman()->callAction(TestAction::make('aktifkan')->table($ebook));
        $this->assertTrue($ebook->refresh()->aktif);

        $this->halaman()->callAction(TestAction::make('hapus')->table($ebook));
        $this->assertFalse(Ebook::query()->whereKey($ebook->getKey())->exists());
    }
}
