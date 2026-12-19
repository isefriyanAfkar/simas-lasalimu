<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\People\Models\Ptk;
use App\Filament\Guru\Pages\HariIni;
use App\Filament\Guru\Pages\IsiJurnal;
use App\Filament\Guru\Pages\MengajarDiLuarJadwal;
use App\Filament\Guru\Pages\Persuratan\RegisterSuratKeluar;
use App\Filament\Guru\Pages\Persuratan\SusunSuratKeluar;
use App\Filament\Pages\Auth\BuatKataSandi;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Widgets\Widget;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Tolak-bawaan panel guru (/guru): semua halaman, resource, dan widget yang
 * terdaftar di panel guru dibaca dari registry panel (bukan daftar tulisan
 * tangan). Petugas Persuratan yang bukan guru (tendik) hanya boleh membuka
 * yang bertanda TerbukaBagiPetugasPersuratan, yaitu halaman awal, buat
 * kata sandi, dan kelak halaman persuratan. Halaman baru di panel guru
 * yang lupa diberi penjaga (KhususGuru) membuat test ini gagal.
 */
class PenjagaBawaanPanelGuruTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('guru');
    }

    public function test_registry_panel_guru_memuat_halaman_yang_dikenal_supaya_penelusuran_tidak_kosong(): void
    {
        $halaman = $this->panel()->getPages();

        foreach ([HariIni::class, IsiJurnal::class, MengajarDiLuarJadwal::class, BuatKataSandi::class] as $kelas) {
            $this->assertContains($kelas, $halaman);
        }
    }

    public function test_tendik_petugas_tidak_bisa_membuka_halaman_panel_guru_yang_tidak_bertanda(): void
    {
        $this->actingAs($this->tendikPetugas()->user);

        $this->assertSame([], $this->halamanTerbuka($this->panel()->getPages()), 'Halaman panel guru ini terbuka bagi tendik petugas tetapi tidak bertanda TerbukaBagiPetugasPersuratan.');
    }

    public function test_get_ke_setiap_halaman_tidak_bertanda_ditolak_403_bagi_tendik_petugas(): void
    {
        $this->actingAs($this->tendikPetugas()->user);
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

    public function test_tendik_petugas_tidak_melihat_menu_halaman_yang_tidak_bertanda(): void
    {
        $this->actingAs($this->tendikPetugas()->user);

        foreach ($this->panel()->getPages() as $halaman) {
            if (! $this->bertanda($halaman)) {
                $this->assertFalse($halaman::shouldRegisterNavigation(), "{$halaman} tampil di menu tendik petugas.");
            }
        }
    }

    public function test_tendik_petugas_tidak_bisa_membuka_resource_panel_guru_yang_tidak_bertanda(): void
    {
        $this->actingAs($this->tendikPetugas()->user);

        $this->assertSame([], $this->halamanTerbuka($this->panel()->getResources()), 'Resource panel guru ini terbuka bagi tendik petugas tetapi tidak bertanda.');
    }

    public function test_tendik_petugas_tidak_melihat_widget_panel_guru_yang_tidak_bertanda(): void
    {
        $this->actingAs($this->tendikPetugas()->user);

        $terlihat = array_values(array_filter(
            $this->panel()->getWidgets(),
            fn (string $widget): bool => ! $this->bertanda($widget) && $widget::canView(),
        ));

        $this->assertSame([], $terlihat, 'Widget panel guru ini tampil bagi tendik petugas tetapi tidak bertanda.');
    }

    public function test_hanya_halaman_awal_dan_buat_kata_sandi_bertanda_selain_namespace_persuratan(): void
    {
        $bertanda = array_filter(
            [...$this->panel()->getPages(), ...$this->panel()->getResources(), ...$this->panel()->getWidgets()],
            fn (string $kelas): bool => $this->bertanda($kelas),
        );

        foreach ($bertanda as $kelas) {
            $this->assertTrue(
                in_array($kelas, [HariIni::class, BuatKataSandi::class], true) || str_starts_with($kelas, 'App\\Filament\\Guru\\Pages\\Persuratan\\'),
                "{$kelas} bertanda TerbukaBagiPetugasPersuratan di luar yang diizinkan.",
            );
        }
    }

    public function test_halaman_persuratan_terdaftar_bertanda_dan_hanya_terbuka_bagi_petugas_atau_pelihat_register(): void
    {
        foreach ([SusunSuratKeluar::class, RegisterSuratKeluar::class] as $kelas) {
            $this->assertContains($kelas, $this->panel()->getPages());
            $this->assertTrue($this->bertanda($kelas), $kelas);
        }

        $this->actingAs($this->tendikPetugas()->user);
        $this->assertTrue(SusunSuratKeluar::canAccess());
        $this->assertTrue(RegisterSuratKeluar::canAccess());
        $this->get('/guru/surat-keluar')->assertOk();
        $this->get('/guru/register-surat-keluar')->assertOk();
    }

    public function test_tendik_dan_guru_biasa_yang_bukan_petugas_tidak_membuka_halaman_persuratan(): void
    {
        $this->tendikPetugas();

        foreach ([Ptk::factory()->tendik()->create()->user, Ptk::factory()->create()->user] as $akun) {
            $this->actingAs($akun);
            $this->assertFalse(SusunSuratKeluar::canAccess());
            $this->assertFalse(RegisterSuratKeluar::canAccess());
            $this->get('/guru/surat-keluar')->assertForbidden();
            $this->get('/guru/register-surat-keluar')->assertForbidden();
        }
    }

    public function test_tendik_petugas_membuka_halaman_awal_dan_profil(): void
    {
        $this->actingAs($this->tendikPetugas()->user);

        $this->get('/guru')->assertOk();
        $this->get('/guru/profile')->assertOk();
    }

    public function test_penelusuran_menandai_halaman_contoh_tanpa_penjaga_sebagai_terbuka(): void
    {
        $this->actingAs($this->tendikPetugas()->user);

        $this->assertSame([HalamanContohTanpaPenjaga::class], $this->halamanTerbuka([HalamanContohTanpaPenjaga::class, HalamanContohBertanda::class]));
        $this->assertTrue(HalamanContohTanpaPenjaga::canAccess());
        $this->assertTrue(WidgetContohTanpaPenjaga::canView());
    }

    public function test_guru_aktif_tetap_membuka_halaman_yang_sebelumnya_terbuka(): void
    {
        $this->actingAs(Ptk::factory()->create()->user);

        foreach ([HariIni::class, IsiJurnal::class, MengajarDiLuarJadwal::class] as $halaman) {
            $this->assertTrue($halaman::canAccess(), $halaman);
        }

        $this->get('/guru')->assertOk();
        $this->get(MengajarDiLuarJadwal::getUrl(panel: 'guru'))->assertOk();
    }

    public function test_guru_yang_juga_petugas_persuratan_tetap_membuka_halaman_guru(): void
    {
        $guru = Ptk::factory()->create();
        $this->aturPetugas($guru);
        $this->actingAs($guru->user);

        foreach ([HariIni::class, IsiJurnal::class, MengajarDiLuarJadwal::class] as $halaman) {
            $this->assertTrue($halaman::canAccess(), $halaman);
        }
    }

    /**
     * Halaman dari $kelas yang terbuka bagi pengguna saat ini padahal tidak
     * bertanda TerbukaBagiPetugasPersuratan.
     *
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
        return is_subclass_of($kelas, TerbukaBagiPetugasPersuratan::class);
    }

    private function panel(): Panel
    {
        return Filament::getPanel('guru');
    }

    private function tendikPetugas(): Ptk
    {
        $tendik = Ptk::factory()->tendik()->create();
        $this->aturPetugas($tendik);

        return $tendik;
    }

    private function aturPetugas(Ptk $ptk): void
    {
        app(PengaturanSekolahService::class)->simpan(User::factory()->superAdmin()->create(), [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'petugas_persuratan_ptk_ids' => [(int) $ptk->getKey()],
        ]);
    }
}

/**
 * Halaman contoh tanpa penjaga: bawaan Filament membukanya bagi siapa saja.
 */
class HalamanContohTanpaPenjaga extends Page {}

/**
 * Halaman contoh yang sengaja bertanda terbuka.
 */
class HalamanContohBertanda extends Page implements TerbukaBagiPetugasPersuratan {}

/**
 * Widget contoh tanpa penjaga.
 */
class WidgetContohTanpaPenjaga extends Widget {}
