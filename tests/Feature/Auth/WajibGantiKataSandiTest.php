<?php

namespace Tests\Feature\Auth;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\UserService;
use App\Domains\People\Models\Ptk;
use App\Filament\Pages\Auth\BuatKataSandi;
use App\Filament\Pages\Auth\Login;
use App\Filament\Support\WajibGantiKataSandi;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\TestCase;

/**
 * Masuk dengan kata sandi sementara dari kartu akun dan wajib membuat kata
 * sandi sendiri, di panel admin dan panel guru. Sekarang Kamis 10 Desember
 * 2026 pukul 10.00; kata sandi sementara berlaku sampai 17 Desember 10.00.
 */
class WajibGantiKataSandiTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', config('app.timezone')));
    }

    public function test_masuk_dengan_kata_sandi_sementara_mencatat_saat_masuk(): void
    {
        [$operator, $kataSandi] = $this->operatorDenganKartu();
        Filament::setCurrentPanel('admin');

        Livewire::test(Login::class)
            ->fillForm(['username' => 'rina', 'password' => $kataSandi])
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($operator);
        $this->assertSame('2026-12-10 10:00:00', $operator->fresh()->terakhir_masuk_pada->format('Y-m-d H:i:s'));
    }

    public function test_kata_sandi_sementara_yang_lewat_batas_ditolak_dengan_pesan_khusus(): void
    {
        [, $kataSandi] = $this->operatorDenganKartu();
        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:01:00', config('app.timezone')));
        Filament::setCurrentPanel('admin');

        Livewire::test(Login::class)
            ->fillForm(['username' => 'rina', 'password' => $kataSandi])
            ->call('authenticate')
            ->assertHasErrors(['data.username' => 'Kata sandi sementara sudah tidak berlaku. Minta operator membuat kartu akun baru.']);

        $this->assertGuest();
    }

    public function test_panel_admin_mengalihkan_ke_buat_kata_sandi(): void
    {
        [$operator] = $this->operatorDenganKartu();
        $this->actingAs($operator);

        $this->get('/admin')->assertRedirect('/admin/buat-kata-sandi');
        $this->get('/admin/pengguna')->assertRedirect('/admin/buat-kata-sandi');
        $this->get('/admin/profile')->assertRedirect('/admin/buat-kata-sandi');
        $this->get('/admin/buat-kata-sandi')->assertOk()->assertSee('Buat kata sandi');
        $this->post('/admin/logout')->assertRedirect();
        $this->assertGuest();
    }

    public function test_panel_guru_mengalihkan_ke_buat_kata_sandi(): void
    {
        $ptk = Ptk::factory()->for(User::factory()->state(['username' => 'hafida']))->create();
        $ptk->user->assignRole(Peran::Guru->value);
        app(UserService::class)->buatKataSandiSementara(User::factory()->operator()->create(), $ptk->user);
        $this->actingAs($ptk->user->fresh());

        $this->get('/guru')->assertRedirect('/guru/buat-kata-sandi');
        $this->get('/guru/isi-jurnal')->assertRedirect('/guru/buat-kata-sandi');
        $this->get('/guru/buat-kata-sandi')->assertOk()->assertSee('Buat kata sandi');
    }

    public function test_penjaga_juga_berlaku_untuk_permintaan_livewire(): void
    {
        $this->assertContains(WajibGantiKataSandi::class, app(PersistentMiddleware::class)->getPersistentMiddleware());
    }

    public function test_akun_tanpa_kewajiban_tidak_dialihkan_dan_tidak_membuka_halaman_buat(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        $this->get('/admin')->assertOk();
        $this->get('/admin/buat-kata-sandi')->assertRedirect('/admin');
    }

    /**
     * Sesudah kata sandi baru disimpan, pemilik tetap masuk di sesi ini dan
     * dibawa ke halaman awal panelnya.
     */
    public function test_membuat_kata_sandi_sendiri_lalu_masuk_ke_panel(): void
    {
        [$operator] = $this->operatorDenganKartu();
        $this->actingAs($operator);
        Filament::setCurrentPanel('admin');

        Livewire::test(BuatKataSandi::class)
            ->fillForm(['password' => 'melati-pagi-27', 'password_confirmation' => 'melati-pagi-27'])
            ->call('simpan')
            ->assertHasNoFormErrors()
            ->assertRedirect(Filament::getPanel('admin')->getUrl());

        $this->assertAuthenticatedAs($operator);
        $this->assertFalse($operator->fresh()->harus_ganti_kata_sandi);
        $this->assertTrue(Hash::check('melati-pagi-27', $operator->fresh()->password));
        $this->get('/admin')->assertOk();
    }

    public function test_galat_aturan_kata_sandi_tampil_di_kolomnya(): void
    {
        [$operator] = $this->operatorDenganKartu();
        $this->actingAs($operator);
        Filament::setCurrentPanel('admin');

        Livewire::test(BuatKataSandi::class)
            ->fillForm(['password' => '12345678', 'password_confirmation' => '12345678'])
            ->call('simpan')
            ->assertHasFormErrors(['password'])
            ->assertSeeText('Kata sandi terlalu mudah ditebak. Pakai gabungan dua kata dan angka, misalnya: melati-pagi-27.');

        $this->assertTrue($operator->fresh()->harus_ganti_kata_sandi);
    }

    /**
     * @return array{User, string}
     */
    private function operatorDenganKartu(): array
    {
        $operator = User::factory()->operator()->create(['name' => 'Rina', 'username' => 'rina']);
        $kartu = app(UserService::class)->buatKataSandiSementara(User::factory()->superAdmin()->create(), $operator);

        return [$operator->fresh(), $kartu->kataSandi];
    }
}
