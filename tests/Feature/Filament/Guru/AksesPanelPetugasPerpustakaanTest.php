<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Panel guru (/guru) terbuka juga bagi Petugas Perpustakaan yang bukan guru,
 * lewat kontrak AksesPanelGuru (kelas gabungan). Halaman mana yang boleh
 * dibuka diuji di PenjagaBawaanPanelGuruTest.
 */
class AksesPanelPetugasPerpustakaanTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_tendik_petugas_perpustakaan_membuka_panel_guru_tetapi_tidak_panel_admin(): void
    {
        $tendik = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$tendik]);

        $this->assertTrue($tendik->user->canAccessPanel(Filament::getPanel('guru')));
        $this->assertFalse($tendik->user->canAccessPanel(Filament::getPanel('admin')));
        $this->assertTrue($tendik->user->bisaMembukaPanel());
        $this->actingAs($tendik->user)->get('/guru')->assertOk();
        $this->actingAs($tendik->user)->get('/admin')->assertForbidden();
    }

    public function test_tendik_yang_bukan_petugas_apa_pun_ditolak(): void
    {
        $this->aturPetugas([Ptk::factory()->tendik()->create()]);
        $lain = Ptk::factory()->tendik()->create();

        $this->assertFalse($lain->user->canAccessPanel(Filament::getPanel('guru')));
        $this->actingAs($lain->user)->get('/guru')->assertForbidden();
    }

    public function test_petugas_yang_dicabut_langsung_kehilangan_akses(): void
    {
        $tendik = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$tendik]);
        $this->actingAs($tendik->user);

        $this->get('/guru')->assertOk();

        $this->aturPetugas([]);

        $this->get('/guru')->assertForbidden();
    }

    /**
     * @param  list<Ptk>  $petugas
     */
    private function aturPetugas(array $petugas): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = array_map(fn (Ptk $ptk): int => (int) $ptk->getKey(), $petugas);
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
    }
}
