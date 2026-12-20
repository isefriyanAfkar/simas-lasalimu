<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Models\Ptk;
use App\Filament\Guru\Pages\HariIni;
use App\Filament\Guru\Pages\Persuratan\RegisterSuratKeluar;
use App\Filament\Guru\Pages\Persuratan\SusunSuratKeluar;
use App\Filament\Pages\Auth\BuatKataSandi;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Tolak-bawaan panel guru (/guru) bagi Petugas Perpustakaan yang bukan guru
 * (tendik), dibaca dari registry panel: hanya yang bertanda
 * TerbukaBagiPetugasPerpustakaan yang terbuka. Petugas persuratan dan
 * petugas perpustakaan tidak membuka halaman modul satunya; halaman baru
 * di panel guru yang lupa diberi penjaga membuat test ini gagal. Bagian
 * petugas persuratan ada di PenjagaBawaanPanelGuruTest.
 */
class PenjagaBawaanPetugasPerpustakaanTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('guru');
    }

    public function test_halaman_awal_dan_buat_kata_sandi_bertanda_perpustakaan_dan_persuratan(): void
    {
        foreach ([HariIni::class, BuatKataSandi::class] as $kelas) {
            $this->assertTrue($this->bertanda($kelas), "{$kelas} tidak bertanda TerbukaBagiPetugasPerpustakaan.");
            $this->assertTrue(is_subclass_of($kelas, TerbukaBagiPetugasPersuratan::class), "{$kelas} tidak bertanda TerbukaBagiPetugasPersuratan.");
        }
    }

    public function test_hanya_halaman_awal_dan_buat_kata_sandi_bertanda_selain_namespace_perpustakaan(): void
    {
        $bertanda = array_filter(
            [...$this->panel()->getPages(), ...$this->panel()->getResources(), ...$this->panel()->getWidgets()],
            fn (string $kelas): bool => $this->bertanda($kelas),
        );

        $this->assertNotEmpty($bertanda);

        foreach ($bertanda as $kelas) {
            $this->assertTrue(
                in_array($kelas, [HariIni::class, BuatKataSandi::class], true) || str_starts_with($kelas, 'App\\Filament\\Guru\\Pages\\Perpustakaan\\'),
                "{$kelas} bertanda TerbukaBagiPetugasPerpustakaan di luar yang diizinkan.",
            );
        }
    }

    public function test_tendik_petugas_perpustakaan_tidak_membuka_halaman_resource_atau_widget_yang_tidak_bertanda(): void
    {
        $this->actingAs($this->tendikPetugasPerpustakaan()->user);

        $this->assertSame([], $this->halamanTerbuka($this->panel()->getPages()), 'Halaman panel guru ini terbuka bagi tendik petugas perpustakaan tetapi tidak bertanda.');
        $this->assertSame([], $this->halamanTerbuka($this->panel()->getResources()), 'Resource panel guru ini terbuka bagi tendik petugas perpustakaan tetapi tidak bertanda.');

        $terlihat = array_values(array_filter(
            $this->panel()->getWidgets(),
            fn (string $widget): bool => ! $this->bertanda($widget) && $widget::canView(),
        ));
        $this->assertSame([], $terlihat);
    }

    public function test_get_ke_setiap_halaman_tidak_bertanda_ditolak_403_bagi_tendik_petugas_perpustakaan(): void
    {
        $this->actingAs($this->tendikPetugasPerpustakaan()->user);
        $diperiksa = 0;

        foreach ($this->panel()->getPages() as $halaman) {
            if ($this->bertanda($halaman)) {
                continue;
            }

            $this->get($halaman::getUrl(panel: 'guru'))->assertForbidden();
            $diperiksa++;
        }

        $this->assertGreaterThan(5, $diperiksa);
    }

    public function test_tendik_petugas_perpustakaan_tidak_membuka_halaman_persuratan_dan_tidak_melihat_menunya(): void
    {
        $this->actingAs($this->tendikPetugasPerpustakaan()->user);

        foreach ([SusunSuratKeluar::class, RegisterSuratKeluar::class] as $halaman) {
            $this->assertFalse($halaman::canAccess(), $halaman);
            $this->assertFalse($halaman::shouldRegisterNavigation(), $halaman);
            $this->get($halaman::getUrl(panel: 'guru'))->assertForbidden();
        }

        foreach ($this->panel()->getPages() as $halaman) {
            if (! $this->bertanda($halaman)) {
                $this->assertFalse($halaman::shouldRegisterNavigation(), "{$halaman} tampil di menu tendik petugas perpustakaan.");
            }
        }
    }

    public function test_tendik_petugas_perpustakaan_membuka_halaman_awal_dan_profil(): void
    {
        $this->actingAs($this->tendikPetugasPerpustakaan()->user);

        $this->get('/guru')->assertOk();
        $this->get('/guru/profile')->assertOk();
    }

    public function test_tendik_yang_bukan_petugas_tetap_ditolak_di_halaman_awal(): void
    {
        $this->tendikPetugasPerpustakaan();

        $this->actingAs(Ptk::factory()->tendik()->create()->user);

        $this->get('/guru')->assertForbidden();
    }

    /**
     * @param  array<array-key, class-string>  $kelas
     * @return list<class-string>
     */
    private function halamanTerbuka(array $kelas): array
    {
        return array_values(array_filter(
            $kelas,
            fn (string $halaman): bool => ! $this->bertanda($halaman) && $halaman::canAccess(),
        ));
    }

    private function bertanda(string $kelas): bool
    {
        return is_subclass_of($kelas, TerbukaBagiPetugasPerpustakaan::class);
    }

    private function panel(): Panel
    {
        return Filament::getPanel('guru');
    }

    private function tendikPetugasPerpustakaan(): Ptk
    {
        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        return $tendik;
    }
}
