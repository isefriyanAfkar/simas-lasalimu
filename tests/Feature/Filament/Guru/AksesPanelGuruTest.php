<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Pages\Auth\Login;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Siapa yang boleh masuk panel guru (/guru) dan panel admin (/admin):
 * - panel guru: akun aktif yang punya data PTK berjenis guru dan berstatus
 *   aktif;
 * - panel admin: akun aktif yang punya peran panel (seperti sebelumnya).
 * Masuk di salah satu halaman login membawa pengguna ke panel yang boleh ia
 * buka, panel halaman itu lebih dulu; akun yang tidak boleh membuka panel
 * mana pun ditolak dengan pesan login biasa.
 */
class AksesPanelGuruTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_guru_aktif_membuka_panel_guru_tetapi_tidak_panel_admin(): void
    {
        $guru = Ptk::factory()->create()->user;

        $this->assertTrue($guru->canAccessPanel(Filament::getPanel('guru')));
        $this->assertFalse($guru->canAccessPanel(Filament::getPanel('admin')));
        $this->actingAs($guru)->get('/guru')->assertOk();
        $this->actingAs($guru)->get('/admin')->assertForbidden();
    }

    public function test_guru_membuka_profilnya_di_panel_guru_untuk_mengganti_kata_sandi(): void
    {
        $this->actingAs(Ptk::factory()->create()->user)->get('/guru/profile')->assertOk()->assertSee('Kata sandi');
    }

    public function test_guru_yang_juga_operator_membuka_kedua_panel(): void
    {
        $guru = Ptk::factory()->create()->user;
        $guru->assignRole(Peran::Operator->value);

        $this->assertTrue($guru->canAccessPanel(Filament::getPanel('guru')));
        $this->assertTrue($guru->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_bukan_guru_aktif_tidak_membuka_panel_guru(): void
    {
        $tendik = Ptk::factory()->tendik()->create()->user;
        $operator = User::factory()->operator()->create();
        $nonaktif = Ptk::factory()->create()->user;
        $nonaktif->update(['status_aktif' => false]);
        $mutasi = Ptk::factory()->create(['status' => StatusPtk::Mutasi]);
        $mutasi->user->assignRole(Peran::Operator->value);
        $siswa = Siswa::factory()->create()->user;

        foreach (['tendik' => $tendik, 'operator' => $operator, 'akun nonaktif' => $nonaktif, 'guru mutasi' => $mutasi->user, 'siswa' => $siswa] as $nama => $akun) {
            $this->assertFalse($akun->refresh()->canAccessPanel(Filament::getPanel('guru')), $nama);
        }

        $this->assertTrue($mutasi->user->canAccessPanel(Filament::getPanel('admin')));
        $this->assertFalse($siswa->canAccessPanel(Filament::getPanel('admin')));
        $this->actingAs($operator)->get('/guru')->assertForbidden();
    }

    public function test_guru_yang_masuk_lewat_login_admin_dibawa_ke_panel_guru(): void
    {
        Ptk::factory()->for(User::factory()->state(['username' => 'hafida']))->create();

        $this->masuk('admin', 'hafida')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getPanel('guru')->getUrl());

        $this->assertAuthenticated();
    }

    public function test_operator_yang_masuk_lewat_login_guru_dibawa_ke_panel_admin(): void
    {
        User::factory()->operator()->create(['username' => 'budi']);

        $this->masuk('guru', 'budi')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getPanel('admin')->getUrl());
    }

    public function test_guru_yang_juga_operator_tetap_di_panel_tempat_ia_masuk(): void
    {
        $guru = Ptk::factory()->for(User::factory()->state(['username' => 'hafida']))->create()->user;
        $guru->assignRole(Peran::Operator->value);

        $this->masuk('guru', 'hafida')->assertRedirect(Filament::getPanel('guru')->getUrl());
    }

    public function test_akun_tanpa_panel_ditolak_dengan_pesan_login_biasa(): void
    {
        Siswa::factory()->for(User::factory()->state(['username' => '1234567890']))->create();

        foreach (['admin', 'guru'] as $panel) {
            $this->masuk($panel, '1234567890')
                ->assertHasErrors(['data.username' => __('filament-panels::auth/pages/login.messages.failed')]);
            $this->assertGuest();
        }
    }

    private function masuk(string $panel, string $username): Testable
    {
        Filament::setCurrentPanel($panel);

        return Livewire::test(Login::class)
            ->fillForm(['username' => $username, 'password' => 'password'])
            ->call('authenticate');
    }
}
