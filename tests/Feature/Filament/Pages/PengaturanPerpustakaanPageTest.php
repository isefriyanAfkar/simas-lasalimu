<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Services\PengaturanPerpustakaanService;
use App\Filament\Pages\KelolaPengaturanPerpustakaan;
use App\Filament\Widgets\PeringatanPetugasPerpustakaan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PengaturanPerpustakaanPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
    }

    public function test_operator_dan_super_admin_membuka_halaman(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get(KelolaPengaturanPerpustakaan::getUrl())
            ->assertOk()
            ->assertSeeText('Pengaturan Perpustakaan');

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(KelolaPengaturanPerpustakaan::getUrl())
            ->assertOk();
    }

    public function test_guru_petugas_dan_pengguna_biasa_tidak_membuka_halaman(): void
    {
        $guru = Ptk::factory()->create();

        $this->actingAs($guru->user)->get(KelolaPengaturanPerpustakaan::getUrl())->assertForbidden();
        $this->actingAs(User::factory()->create())->get(KelolaPengaturanPerpustakaan::getUrl())->assertForbidden();
    }

    /**
     * Petugas Perpustakaan (guru maupun tendik) dan Petugas Persuratan tidak
     * punya izin pengaturan: halaman dan penyimpanan sama-sama ditolak.
     */
    public function test_petugas_perpustakaan_dan_petugas_persuratan_ditolak_membuka_dan_menyimpan(): void
    {
        $guruPetugas = Ptk::factory()->create();
        $tendikPetugas = Ptk::factory()->tendik()->create();
        $petugasSurat = Ptk::factory()->tendik()->create();

        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $guruPetugas->getKey(), (int) $tendikPetugas->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        foreach ([$guruPetugas, $tendikPetugas, $petugasSurat] as $ptk) {
            $this->actingAs($ptk->user);

            $this->assertFalse(KelolaPengaturanPerpustakaan::canAccess());
            $this->get(KelolaPengaturanPerpustakaan::getUrl())->assertForbidden();

            Livewire::test(KelolaPengaturanPerpustakaan::class)->assertForbidden();

            try {
                app(PengaturanPerpustakaanService::class)->simpan($ptk->user, ['petugas_ptk_ids' => [(int) $ptk->getKey()], 'batas_pinjam_siswa_hari' => 10]);
                $this->fail('Service seharusnya menolak akun ini.');
            } catch (AuthorizationException) {
                $this->assertSame(7, app(PengaturanPerpustakaan::class)->batas_pinjam_siswa_hari);
            }
        }
    }

    public function test_operator_menyimpan_petugas_dan_batas_lewat_aksi(): void
    {
        $tendik = Ptk::factory()->tendik()->create();
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(KelolaPengaturanPerpustakaan::class)
            ->callAction('ubahPengaturan', ['petugas_ptk_ids' => [$tendik->getKey()], 'batas_pinjam_siswa_hari' => 6])
            ->assertHasNoActionErrors();

        $this->assertSame([(int) $tendik->getKey()], app(PengaturanPerpustakaan::class)->petugas_ptk_ids);
        $this->assertSame(6, app(PengaturanPerpustakaan::class)->batas_pinjam_siswa_hari);
    }

    public function test_batas_di_luar_rentang_ditolak_di_aksi(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(KelolaPengaturanPerpustakaan::class)
            ->callAction('ubahPengaturan', ['petugas_ptk_ids' => [], 'batas_pinjam_siswa_hari' => 31])
            ->assertHasActionErrors(['batas_pinjam_siswa_hari']);
    }

    public function test_peringatan_dasbor_tampil_bagi_operator_tanpa_petugas_dan_hilang_bila_ada(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $this->assertTrue(PeringatanPetugasPerpustakaan::canView());

        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) Ptk::factory()->tendik()->create()->getKey()];
        $pengaturan->save();

        $this->assertFalse(PeringatanPetugasPerpustakaan::canView());
    }

    public function test_peringatan_dasbor_tidak_tampil_bagi_guru_dan_pengguna_biasa(): void
    {
        $this->actingAs(Ptk::factory()->create()->user);
        $this->assertFalse(PeringatanPetugasPerpustakaan::canView());

        $this->actingAs(User::factory()->create());
        $this->assertFalse(PeringatanPetugasPerpustakaan::canView());
    }
}
