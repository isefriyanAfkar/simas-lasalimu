<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Services\UserService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Filament\Pages\Auth\Login;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Panel guru (/guru) terbuka juga bagi PTK aktif yang menjadi Petugas
 * Persuratan, guru maupun tendik, lewat kontrak AksesPanelGuru. Akun
 * tendik yang bukan petugas, petugas yang PTK atau akunnya nonaktif, tetap
 * ditolak. Halaman mana yang boleh dibuka tendik petugas diuji di
 * PenjagaBawaanPanelGuruTest.
 */
class AksesPanelPetugasPersuratanTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_tendik_petugas_membuka_panel_guru_tetapi_tidak_panel_admin(): void
    {
        $tendik = $this->tendikPetugas()->user;

        $this->assertTrue($tendik->canAccessPanel(Filament::getPanel('guru')));
        $this->assertFalse($tendik->canAccessPanel(Filament::getPanel('admin')));
        $this->assertTrue($tendik->bisaMembukaPanel());
        $this->actingAs($tendik)->get('/guru')->assertOk();
        $this->actingAs($tendik)->get('/admin')->assertForbidden();
    }

    public function test_tendik_yang_bukan_petugas_tetap_ditolak(): void
    {
        $this->tendikPetugas();
        $lain = Ptk::factory()->tendik()->create()->user;

        $this->assertFalse($lain->canAccessPanel(Filament::getPanel('guru')));
        $this->assertFalse($lain->bisaMembukaPanel());
        $this->actingAs($lain)->get('/guru')->assertForbidden();
    }

    public function test_petugas_yang_akun_atau_ptk_nonaktif_ditolak(): void
    {
        $akunNonaktif = $this->tendikPetugas();
        $akunNonaktif->user->update(['status_aktif' => false]);
        $ptkPensiun = $this->tendikPetugas();
        $ptkPensiun->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        $this->assertFalse($akunNonaktif->user->refresh()->canAccessPanel(Filament::getPanel('guru')));
        $this->assertFalse($ptkPensiun->user->refresh()->canAccessPanel(Filament::getPanel('guru')));
        $this->actingAs($akunNonaktif->user->refresh())->get('/guru')->assertForbidden();
    }

    public function test_petugas_tidak_membuka_panel_admin_walau_punya_ptk(): void
    {
        $guruPetugas = Ptk::factory()->create();
        $this->aturPetugas([$guruPetugas]);

        $this->assertTrue($guruPetugas->user->canAccessPanel(Filament::getPanel('guru')));
        $this->assertFalse($guruPetugas->user->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_tendik_petugas_yang_masuk_lewat_login_admin_dibawa_ke_panel_guru(): void
    {
        $tendik = Ptk::factory()->tendik()->for(User::factory()->state(['username' => 'budi']))->create();
        $this->aturPetugas([$tendik]);

        $this->masuk('admin', 'budi')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getPanel('guru')->getUrl());
    }

    public function test_akun_operator_yang_tertaut_ke_ptk_tendik_petugas_membuka_kedua_panel_berurutan_tanpa_pengalihan(): void
    {
        $tendik = Ptk::factory()->tendik()->for(User::factory()->state(['username' => 'budi']))->create();
        $tendik->user->assignRole(Peran::Operator->value);
        $this->aturPetugas([$tendik]);

        $this->masuk('admin', 'budi')->assertHasNoErrors()->assertRedirect(Filament::getPanel('admin')->getUrl());
        $this->assertAuthenticatedAs($tendik->user);

        $this->get('/admin')->assertOk();
        $this->get('/guru')->assertOk();
        $this->get('/admin')->assertOk();
        $this->assertAuthenticatedAs($tendik->user);
    }

    public function test_tendik_petugas_dengan_kata_sandi_sementara_dibawa_ke_buat_kata_sandi_bukan_berputar(): void
    {
        $tendik = $this->tendikPetugas();
        app(UserService::class)->buatKataSandiSementara(User::factory()->superAdmin()->create(), $tendik->user);

        $this->actingAs($tendik->user->refresh())
            ->get('/guru')
            ->assertRedirect('/guru/buat-kata-sandi');
        $this->actingAs($tendik->user->refresh())
            ->get('/guru/buat-kata-sandi')
            ->assertOk();
    }

    public function test_petugas_yang_dicabut_dari_pengaturan_langsung_kehilangan_akses_pada_permintaan_berikutnya(): void
    {
        $tendik = $this->tendikPetugas();
        $this->actingAs($tendik->user->refresh());

        $this->get('/guru')->assertOk();

        app(PengaturanSekolahService::class)->simpan(User::factory()->superAdmin()->create(), [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'petugas_persuratan_ptk_ids' => [],
        ]);

        $this->get('/guru')->assertForbidden();
        $this->get('/guru/buat-kata-sandi')->assertForbidden();
    }

    public function test_tendik_bukan_petugas_dengan_kata_sandi_sementara_tetap_ditolak_di_guru_dan_tidak_dialihkan(): void
    {
        $this->tendikPetugas();
        $lain = Ptk::factory()->tendik()->create();
        $lain->user->forceFill(['harus_ganti_kata_sandi' => true])->save();

        $this->actingAs($lain->user->refresh())->get('/guru')->assertForbidden();
        $this->actingAs($lain->user->refresh())->get('/guru/buat-kata-sandi')->assertForbidden();
    }

    private function tendikPetugas(): Ptk
    {
        $tendik = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$tendik]);

        return $tendik;
    }

    /**
     * @param  list<Ptk>  $petugas
     */
    private function aturPetugas(array $petugas): void
    {
        app(PengaturanSekolahService::class)->simpan(User::factory()->superAdmin()->create(), [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'petugas_persuratan_ptk_ids' => array_values(array_unique([
                ...app(PengaturanSekolah::class)->petugas_persuratan_ptk_ids,
                ...array_map(fn (Ptk $ptk): int => (int) $ptk->getKey(), $petugas),
            ])),
        ]);
    }

    private function masuk(string $panel, string $username): Testable
    {
        Filament::setCurrentPanel($panel);

        return Livewire::test(Login::class)
            ->fillForm(['username' => $username, 'password' => 'password'])
            ->call('authenticate');
    }
}
