<?php

namespace Tests\Feature\Domains\Kesiswaan;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\UserService;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Peran BK dan Pembina Kesiswaan beserta izin poinnya, dan pencatatan
 * pemberian serta pencabutan perannya di log aktivitas.
 */
class PeranKesiswaanTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    /**
     * @return list<string>
     */
    private function izin(string $peran): array
    {
        $nama = Role::findByName($peran, 'web')->permissions->pluck('name')->all();
        sort($nama);

        return $nama;
    }

    public function test_the_two_roles_exist_open_the_panel_and_have_labels(): void
    {
        $this->assertSame('bk', Peran::Bk->value);
        $this->assertSame('BK', Peran::Bk->label());
        $this->assertSame('pembina_kesiswaan', Peran::PembinaKesiswaan->value);
        $this->assertSame('Pembina Kesiswaan', Peran::PembinaKesiswaan->label());
        $this->assertTrue(Peran::Bk->aksesPanel());
        $this->assertTrue(Peran::PembinaKesiswaan->aksesPanel());
        $this->assertNotNull(Role::findByName('bk', 'web'));
        $this->assertNotNull(Role::findByName('pembina_kesiswaan', 'web'));
    }

    public function test_bk_may_record_and_cancel_violations_and_record_follow_ups(): void
    {
        $this->assertSame(['Batal:CatatanPoin', 'Catat:TindakLanjutPoin', 'Create:CatatanPoin'], $this->izin('bk'));
    }

    public function test_pembina_kesiswaan_may_only_record_violations(): void
    {
        $this->assertSame(['Create:CatatanPoin'], $this->izin('pembina_kesiswaan'));
    }

    public function test_operator_holds_the_achievement_and_rule_permissions_but_no_bk_permissions(): void
    {
        $izin = $this->izin('operator');

        foreach (['Create:CatatanPrestasi', 'ViewAny:AturanPoin', 'View:AturanPoin', 'Create:AturanPoin', 'Update:AturanPoin'] as $perlu) {
            $this->assertContains($perlu, $izin);
        }

        foreach (['Create:CatatanPoin', 'Batal:CatatanPoin', 'Catat:TindakLanjutPoin', 'Delete:AturanPoin'] as $dilarang) {
            $this->assertNotContains($dilarang, $izin);
        }
    }

    public function test_every_point_permission_exists_and_the_seeder_is_repeatable(): void
    {
        $this->seed(PeranDanIzinSeeder::class);

        foreach (['Create:CatatanPoin', 'Batal:CatatanPoin', 'Create:CatatanPrestasi', 'Catat:TindakLanjutPoin', 'ViewAny:AturanPoin', 'View:AturanPoin', 'Create:AturanPoin', 'Update:AturanPoin'] as $izin) {
            $this->assertSame(1, Permission::query()->where('name', $izin)->count(), $izin);
        }

        $this->assertSame(['Batal:CatatanPoin', 'Catat:TindakLanjutPoin', 'Create:CatatanPoin'], $this->izin('bk'));
    }

    public function test_only_a_super_admin_may_grant_the_two_roles(): void
    {
        $service = app(UserService::class);
        $operator = User::factory()->operator()->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertFalse($service->canGrantRole($operator, Peran::Bk));
        $this->assertFalse($service->canGrantRole($operator, Peran::PembinaKesiswaan));
        $this->assertTrue($service->canGrantRole($superAdmin, Peran::Bk));
        $this->assertTrue($service->canGrantRole($superAdmin, Peran::PembinaKesiswaan));
    }

    public function test_granting_the_bk_role_is_logged_with_the_role(): void
    {
        $guru = Ptk::factory()->create()->user;

        app(UserService::class)->update(User::factory()->superAdmin()->create(), $guru, $this->data($guru, 'bk'));

        $this->assertEqualsCanonicalizing(['guru', 'bk'], $guru->refresh()->getRoleNames()->all());
        $log = Activity::query()->where('event', 'role_berubah')->sole();
        $this->assertSame(['peran' => 'bk'], $log->attribute_changes['attributes']);
        $this->assertSame(['peran' => null], $log->attribute_changes['old']);
    }

    public function test_revoking_the_pembina_kesiswaan_role_is_logged_with_the_role(): void
    {
        $guru = Ptk::factory()->create()->user;
        $guru->assignRole(Peran::PembinaKesiswaan->value);

        app(UserService::class)->update(User::factory()->superAdmin()->create(), $guru, $this->data($guru, null));

        $this->assertSame(['guru'], $guru->refresh()->getRoleNames()->all());
        $log = Activity::query()->where('event', 'role_berubah')->sole();
        $this->assertSame(['peran' => null], $log->attribute_changes['attributes']);
        $this->assertSame(['peran' => 'pembina_kesiswaan'], $log->attribute_changes['old']);
    }

    /**
     * @return array{name: string, username: string, email: string|null, peran: mixed}
     */
    private function data(User $user, mixed $peran): array
    {
        return [
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'peran' => $peran,
        ];
    }
}
