<?php

namespace Tests\Feature\Filament\Resources\Users;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\UserService;
use App\Domains\People\Models\Ptk;
use App\Filament\Resources\Users\Pages\ListUsers;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Text;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Kartu akun per orang di Kelola Pengguna. Operator tidak pernah mengetik
 * kata sandi orang lain; hanya akun perangkat presensi yang masih memakai
 * "Atur ulang kata sandi" yang diketik.
 */
class KartuAkunPenggunaTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', config('app.timezone')));
    }

    public function test_buat_kartu_akun_mengunduh_kartu_satu_orang(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $guru = $this->guru('ani');

        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('aturUlangKataSandi')->table($guru))
            ->callAction(TestAction::make('buatKartuAkun')->table($guru), data: ['kertas' => 'a4'])
            ->assertHasNoFormErrors()
            ->assertFileDownloaded('kartu-akun-ani.pdf');

        $this->assertTrue($guru->fresh()->harus_ganti_kata_sandi);
        $this->assertFalse(Hash::check('password', $guru->fresh()->password));
    }

    public function test_dialog_menyebut_akun_yang_sudah_aktif_dipakai(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $guru = $this->guru('budi');
        $guru->forceFill(['terakhir_masuk_pada' => '2026-12-01 07:00:00'])->save();

        Livewire::test(ListUsers::class)
            ->mountAction(TestAction::make('buatKartuAkun')->table($guru))
            ->assertSchemaComponentVisible('peringatan')
            ->assertSchemaComponentExists('peringatan', checkComponentUsing: fn (Text $teks): bool => (string) $teks->getContent()
                === 'Akun ini sudah aktif dipakai. Pemiliknya akan keluar dari semua perangkat dan tidak bisa masuk sampai menerima kartu baru.');
    }

    public function test_dialog_akun_yang_belum_pernah_masuk_tanpa_peringatan(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(ListUsers::class)
            ->mountAction(TestAction::make('buatKartuAkun')->table($this->guru('ani')))
            ->assertSchemaComponentHidden('peringatan')
            ->assertSchemaComponentHidden('kartuMasihBerlaku');
    }

    public function test_dialog_menyebut_kartu_yang_masih_berlaku(): void
    {
        $operator = User::factory()->operator()->create();
        $this->actingAs($operator);
        $guru = $this->guru('ani');
        $guru->forceFill(['terakhir_masuk_pada' => '2026-12-01 07:00:00'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 13:00:00', config('app.timezone')));
        app(UserService::class)->buatKataSandiSementara($operator, $guru);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', config('app.timezone')));

        Livewire::test(ListUsers::class)
            ->mountAction(TestAction::make('buatKartuAkun')->table($guru->fresh()))
            ->assertSchemaComponentHidden('peringatan')
            ->assertSchemaComponentVisible('kartuMasihBerlaku')
            ->assertSchemaComponentExists('kartuMasihBerlaku', checkComponentUsing: fn (Text $teks): bool => (string) $teks->getContent()
                === 'Akun ini punya kartu yang masih berlaku (dicetak 8 Desember). Kartu itu tidak bisa dipakai lagi.');
    }

    /**
     * Akun perangkat presensi tidak pernah diberi kartu akun, walaupun
     * terhubung ke PTK; kata sandinya tetap diatur ulang dengan diketik.
     */
    public function test_akun_perangkat_presensi_tidak_ditawari_kartu_akun(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $guruPerangkat = $this->guru('eka');
        $guruPerangkat->assignRole(Peran::PerangkatPresensi->value);

        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('buatKartuAkun')->table($guruPerangkat))
            ->assertActionVisible(TestAction::make('aturUlangKataSandi')->table($guruPerangkat))
            ->callAction(TestAction::make('aturUlangKataSandi')->table($guruPerangkat), data: [
                'password' => 'kata-sandi-baru-123',
                'password_confirmation' => 'kata-sandi-baru-123',
            ])
            ->assertHasNoFormErrors();

        $this->assertTrue(Hash::check('kata-sandi-baru-123', $guruPerangkat->fresh()->password));
        $this->assertFalse($guruPerangkat->fresh()->harus_ganti_kata_sandi);
    }

    public function test_akun_sendiri_tidak_ditawari_kartu_akun(): void
    {
        $operator = User::factory()->operator()->create();
        $this->actingAs($operator);

        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('buatKartuAkun')->table($operator));
    }

    private function guru(string $username): User
    {
        return Ptk::factory()->for(User::factory()->state(['username' => $username]))->create()->user;
    }
}
