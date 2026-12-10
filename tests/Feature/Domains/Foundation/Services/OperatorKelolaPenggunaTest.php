<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PelanggaranAturanPengguna;
use App\Domains\Foundation\Services\UserService;
use App\Domains\People\Models\Ptk;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * An operator sees every account in Kelola Pengguna and changes the others,
 * but never an account holding super_admin or operator, its own included
 * (its own name, password and biodata go through the Profil page). Enforced
 * by UserPolicy and UserService alike.
 */
class OperatorKelolaPenggunaTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_an_operator_sees_every_account(): void
    {
        $operator = User::factory()->operator()->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertTrue($operator->can('viewAny', User::class));
        $this->assertTrue($operator->can('view', $superAdmin));
        $this->assertFalse($operator->can('create', User::class));
    }

    /**
     * @return array<string, array{Closure(User): User}>
     */
    public static function akunTerlindung(): array
    {
        return [
            'super_admin' => [fn (User $operator): User => User::factory()->superAdmin()->create()],
            'operator lain' => [fn (User $operator): User => User::factory()->operator()->create()],
            'dirinya sendiri' => [fn (User $operator): User => $operator],
        ];
    }

    /**
     * @param  Closure(User): User  $sasaran
     */
    #[DataProvider('akunTerlindung')]
    public function test_an_operator_may_not_change_a_super_admin_or_an_operator_account(Closure $sasaran): void
    {
        $operator = User::factory()->operator()->create();
        $akun = $sasaran($operator);
        $peranAwal = $akun->getRoleNames()->all();
        $kataSandiAwal = $akun->getAuthPassword();

        $this->assertFalse($operator->can('update', $akun));
        $this->assertDitolak(fn () => $this->service()->update($operator, $akun, ['name' => 'Nama Baru', 'username' => $akun->username, 'email' => $akun->email, 'peran' => $akun->peranPanel()?->value]));
        $this->assertDitolak(fn () => $this->service()->update($operator, $akun, ['name' => $akun->name, 'username' => $akun->username, 'email' => $akun->email, 'peran' => Peran::PetugasPresensi->value]));
        $this->assertDitolak(fn () => $this->service()->deactivate($operator, $akun));
        $this->assertDitolak(fn () => $this->service()->resetPassword($operator, $akun, 'rahasia-baru-123'));

        $akun->forceFill(['status_aktif' => false])->saveQuietly();
        $this->assertDitolak(fn () => $this->service()->activate($operator, $akun));

        $akun->refresh();
        $this->assertNotSame('Nama Baru', $akun->name);
        $this->assertSame($peranAwal, $akun->getRoleNames()->all());
        $this->assertSame($kataSandiAwal, $akun->getAuthPassword());
    }

    /**
     * @return array<string, array{Peran}>
     */
    public static function peranTerlarang(): array
    {
        return [
            'super_admin' => [Peran::SuperAdmin],
            'operator' => [Peran::Operator],
        ];
    }

    #[DataProvider('peranTerlarang')]
    public function test_an_operator_may_not_create_or_grant_super_admin_or_operator(Peran $peran): void
    {
        $operator = User::factory()->operator()->create();
        $guru = Ptk::factory()->create()->user;

        $pesan = PelanggaranAturanPengguna::tidakBolehMemberiPeran($peran->value)->getMessage();
        $this->assertDitolak(fn () => $this->service()->create($operator, ['name' => 'Budi', 'username' => 'budi', 'password' => 'rahasia-baru-123', 'peran' => $peran->value]), $pesan);
        $this->assertDitolak(fn () => $this->service()->update($operator, $guru, ['name' => $guru->name, 'username' => $guru->username, 'email' => $guru->email, 'peran' => $peran->value]), $pesan);

        $this->assertDatabaseMissing('users', ['username' => 'budi']);
        $this->assertSame(['guru'], $guru->refresh()->getRoleNames()->all());
    }

    public function test_an_operator_gives_a_teacher_the_petugas_role_and_it_is_logged(): void
    {
        $operator = User::factory()->operator()->create();
        $guru = Ptk::factory()->create()->user;

        $this->assertTrue($operator->can('update', $guru));
        $this->service()->update($operator, $guru, ['name' => $guru->name, 'username' => $guru->username, 'email' => $guru->email, 'peran' => Peran::PetugasPresensi->value]);

        $this->assertEqualsCanonicalizing(['guru', 'petugas_presensi'], $guru->refresh()->getRoleNames()->all());
        $log = Activity::query()->where('event', 'role_berubah')->sole();
        $this->assertTrue($log->causer->is($operator));
        $this->assertTrue($log->subject->is($guru));
        $this->assertSame(['peran' => 'petugas_presensi'], $log->attribute_changes['attributes']);
    }

    /**
     * Akun guru tidak diatur ulang dengan kata sandi yang diketik (memakai
     * kartu akun); akun perangkat presensi masih.
     */
    public function test_an_operator_deactivates_a_teacher_account_and_resets_a_device_account_and_both_are_logged(): void
    {
        $operator = User::factory()->operator()->create();
        $guru = Ptk::factory()->create()->user;
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);

        $this->service()->deactivate($operator, $guru);
        $this->service()->resetPassword($operator, $perangkat, 'rahasia-baru-123');

        $this->assertFalse($guru->refresh()->status_aktif);
        $this->assertSame(1, Activity::query()->where('causer_id', $operator->id)->where('subject_id', $guru->id)->count());
        $this->assertSame(1, Activity::query()->where('causer_id', $operator->id)->where('subject_id', $perangkat->id)->count());
    }

    /**
     * Rejected by the rule under test: the guard of Kelola Pengguna, or the
     * role grant rule when $pesan names it.
     */
    private function assertDitolak(Closure $operasi, ?string $pesan = null): void
    {
        try {
            $operasi();
        } catch (PelanggaranAturanPengguna $exception) {
            $this->assertSame($pesan ?? PelanggaranAturanPengguna::tidakBolehMengelola()->getMessage(), $exception->getMessage());

            return;
        }

        $this->fail('The operator was allowed.');
    }

    private function service(): UserService
    {
        return app(UserService::class);
    }
}
