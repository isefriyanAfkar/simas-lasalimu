<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PelanggaranAturanPengguna;
use App\Domains\Foundation\Services\UserService;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The two attendance roles: Petugas Presensi (a teacher's own account, as
 * its panel role next to the guru role) and Perangkat Presensi (the account
 * of the gate laptop). Both are panel roles that a super_admin or an
 * operator may grant.
 */
class PeranPresensiTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pemberi(): array
    {
        return [
            'super_admin' => ['superAdmin'],
            'operator' => ['operator'],
        ];
    }

    #[DataProvider('pemberi')]
    public function test_a_teacher_account_gets_the_petugas_role_next_to_the_guru_role(string $pemberi): void
    {
        $guru = Ptk::factory()->create()->user;

        $this->service()->update(User::factory()->{$pemberi}()->create(), $guru, $this->data($guru, Peran::PetugasPresensi->value));

        $guru->refresh();
        $this->assertEqualsCanonicalizing(['guru', 'petugas_presensi'], $guru->getRoleNames()->all());
        $this->assertTrue($guru->canAccessPanel(Filament::getPanel('admin')));
        $this->assertSame(Peran::PetugasPresensi, $guru->peranPanel());
    }

    public function test_a_teacher_account_may_still_be_an_operator(): void
    {
        $guru = Ptk::factory()->create()->user;

        $this->service()->update(User::factory()->superAdmin()->create(), $guru, $this->data($guru, Peran::Operator->value));

        $this->assertEqualsCanonicalizing(['guru', 'operator'], $guru->refresh()->getRoleNames()->all());
    }

    #[DataProvider('pemberi')]
    public function test_a_device_account_is_created_with_the_perangkat_role(string $pemberi): void
    {
        $perangkat = $this->service()->create(User::factory()->{$pemberi}()->create(), [
            'name' => 'Laptop Piket Gerbang',
            'username' => 'gerbang1',
            'password' => 'rahasia-baru-123',
            'peran' => Peran::PerangkatPresensi->value,
        ]);

        $this->assertSame(['perangkat_presensi'], $perangkat->getRoleNames()->all());
        $this->assertTrue($perangkat->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_the_perangkat_role_is_refused_for_a_staff_account(): void
    {
        $guru = Ptk::factory()->create()->user;

        try {
            $this->service()->update(User::factory()->superAdmin()->create(), $guru, $this->data($guru, Peran::PerangkatPresensi->value));
            $this->fail('A staff account became a device account.');
        } catch (ValidationException $exception) {
            $this->assertSame(['peran' => [UserService::PESAN_PERAN_PERANGKAT]], $exception->errors());
        }

        $this->assertSame(['guru'], $guru->refresh()->getRoleNames()->all());
    }

    /**
     * @return array<string, array{Peran}>
     */
    public static function peranPresensi(): array
    {
        return [
            'petugas' => [Peran::PetugasPresensi],
            'perangkat' => [Peran::PerangkatPresensi],
        ];
    }

    #[DataProvider('peranPresensi')]
    public function test_a_student_account_gets_no_attendance_role(Peran $peran): void
    {
        $siswa = Siswa::factory()->create()->user;

        $this->expectException(ValidationException::class);

        $this->service()->update(User::factory()->superAdmin()->create(), $siswa, $this->data($siswa, $peran->value));
    }

    public function test_an_operator_may_grant_the_attendance_roles_but_no_other_panel_role(): void
    {
        $operator = User::factory()->operator()->create();

        $this->assertTrue($this->service()->canGrantRole($operator, Peran::PetugasPresensi));
        $this->assertTrue($this->service()->canGrantRole($operator, Peran::PerangkatPresensi));
        $this->assertFalse($this->service()->canGrantRole($operator, Peran::Operator));
        $this->assertFalse($this->service()->canGrantRole($operator, Peran::SuperAdmin));
        $this->assertSame(
            ['petugas_presensi' => 'Petugas Presensi', 'perangkat_presensi' => 'Perangkat Presensi'],
            $this->service()->grantableRoleOptions($operator),
        );
    }

    public function test_a_petugas_may_grant_no_panel_role(): void
    {
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        $this->assertFalse($this->service()->canGrantRole($petugas, Peran::PetugasPresensi));
        $this->assertFalse($this->service()->canGrantRole($petugas, Peran::PerangkatPresensi));
        $this->assertSame([], $this->service()->grantableRoleOptions($petugas));
    }

    public function test_an_operator_takes_the_petugas_role_away_and_the_guru_role_stays(): void
    {
        $guru = Ptk::factory()->create()->user;
        $guru->assignRole(Peran::PetugasPresensi->value);

        $this->service()->update(User::factory()->operator()->create(), $guru, $this->data($guru, null));

        $this->assertSame(['guru'], $guru->refresh()->getRoleNames()->all());
        $this->assertFalse($guru->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_an_operator_may_not_take_the_operator_role_from_another_account_to_make_it_petugas(): void
    {
        $lain = User::factory()->operator()->create();

        $this->expectException(PelanggaranAturanPengguna::class);

        $this->service()->update(User::factory()->operator()->create(), $lain, $this->data($lain, Peran::PetugasPresensi->value));
    }

    public function test_the_petugas_holds_the_attendance_permissions_and_nothing_of_the_master_data(): void
    {
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        $this->assertEqualsCanonicalizing([
            'Pindai:PresensiHarian',
            'ViewAny:PresensiHarian', 'View:PresensiHarian', 'Create:PresensiHarian', 'Update:PresensiHarian',
            'ViewAny:KartuPresensi', 'View:KartuPresensi', 'Create:KartuPresensi', 'Update:KartuPresensi',
            'ViewAny:PenggantianGuru', 'Create:PenggantianGuru', 'Delete:PenggantianGuru',
            'ViewAny:PertemuanKelas', 'IsiAlasan:PertemuanKelas',
        ], $petugas->getAllPermissions()->pluck('name')->all());
    }

    public function test_the_device_holds_only_the_scan_permission(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);

        $this->assertSame(['Pindai:PresensiHarian'], $perangkat->getAllPermissions()->pluck('name')->all());
    }

    public function test_the_operator_holds_every_attendance_permission(): void
    {
        $operator = User::factory()->operator()->create();

        foreach ([...PeranDanIzinSeeder::PETUGAS_PRESENSI_PERMISSIONS, ...PeranDanIzinSeeder::WAKTU_PRESENSI_PERMISSIONS, ...PeranDanIzinSeeder::HARI_LIBUR_PERMISSIONS, 'BukaKunci:PertemuanKelas'] as $izin) {
            $this->assertTrue($operator->can($izin), $izin);
        }
    }

    /**
     * @return array{name: string, username: string, email: string|null, peran: string|null}
     */
    private function data(User $user, ?string $peran): array
    {
        return ['name' => $user->name, 'username' => $user->username, 'email' => $user->email, 'peran' => $peran];
    }

    private function service(): UserService
    {
        return app(UserService::class);
    }
}
