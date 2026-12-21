<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Pages\LihatRekapPerpustakaan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Rekap Perpustakaan di panel admin (/admin/rekap-perpustakaan): hanya
 * operator dan super admin (izin View:RekapPerpustakaan dari
 * PeranDanIzinSeeder). Angkanya diuji di RekapPerpustakaanTest.
 */
class RekapPerpustakaanPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        $this->travelTo('2026-12-21 08:00:00');
    }

    public function test_operator_dan_super_admin_membuka_halaman_dan_melihat_menunya(): void
    {
        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)
                ->get(LihatRekapPerpustakaan::getUrl())
                ->assertOk()
                ->assertSeeText('Rekap Perpustakaan')
                ->assertSeeText('Desember 2026');
            $this->assertTrue(LihatRekapPerpustakaan::canAccess());
            $this->assertTrue(LihatRekapPerpustakaan::shouldRegisterNavigation());
        }
    }

    public function test_izin_halaman_ada_di_seeder_dan_hanya_operator_yang_memegangnya(): void
    {
        $this->assertContains('View:RekapPerpustakaan', PeranDanIzinSeeder::OPERATOR_PERMISSIONS);
        $this->assertTrue(User::factory()->operator()->create()->can('View:RekapPerpustakaan'));
        $this->assertFalse(User::factory()->create()->can('View:RekapPerpustakaan'));
        $this->assertContains(LihatRekapPerpustakaan::class, config('filament-shield.pages.exclude'));
    }

    public function test_petugas_kepala_sekolah_guru_tendik_petugas_persuratan_dan_siswa_ditolak(): void
    {
        $petugas = Ptk::factory()->create();
        $kepala = Ptk::factory()->create();
        $petugasSurat = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $petugas->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $kepala->getKey();
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        foreach ([$petugas->user, $kepala->user, Ptk::factory()->create()->user, Ptk::factory()->tendik()->create()->user, $petugasSurat->user, Siswa::factory()->create()->user, User::factory()->create()] as $akun) {
            $this->actingAs($akun)->get(LihatRekapPerpustakaan::getUrl())->assertForbidden();
            $this->assertFalse(LihatRekapPerpustakaan::canAccess());
            $this->assertFalse(LihatRekapPerpustakaan::shouldRegisterNavigation());
            Livewire::test(LihatRekapPerpustakaan::class)->assertForbidden();
        }
    }

    public function test_koleksi_tanpa_kolom_tersedia_di_bulan_berjalan_maupun_lampau(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(LihatRekapPerpustakaan::class)
            ->assertSet('bulan', '2026-12')
            ->assertSeeText('Judul aktif')
            ->assertDontSeeText('Tersedia')
            ->set('bulan', '2026-10')
            ->assertSeeText('Oktober 2026')
            ->assertSeeText('Judul aktif')
            ->assertDontSeeText('Tersedia')
            ->assertDontSeeText('bukan akhir bulan');
    }
}
