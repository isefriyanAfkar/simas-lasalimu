<?php

namespace Tests\Feature\Domains\Kesiswaan;

use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Izin poin yang dipegang operator lewat PeranDanIzinSeeder. BK dan Pembina
 * Kesiswaan tidak memakai peran Spatie, sehingga tidak ada peran maupun
 * izin untuk mereka.
 */
class IzinPoinOperatorTest extends TestCase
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

    public function test_operator_holds_the_achievement_and_rule_permissions_without_delete(): void
    {
        $izin = $this->izin('operator');

        foreach (['Create:CatatanPrestasi', 'Create:SaldoAwalPoin', 'ViewAny:AturanPoin', 'View:AturanPoin', 'Create:AturanPoin', 'Update:AturanPoin'] as $perlu) {
            $this->assertContains($perlu, $izin);
        }

        $this->assertNotContains('Delete:AturanPoin', $izin);
    }

    public function test_no_bk_or_pembina_roles_and_no_violation_or_follow_up_permissions_exist(): void
    {
        $this->assertNull(Role::query()->where('name', 'bk')->first());
        $this->assertNull(Role::query()->where('name', 'pembina_kesiswaan')->first());

        foreach (['Create:CatatanPoin', 'Batal:CatatanPoin', 'Catat:TindakLanjutPoin'] as $dilarang) {
            $this->assertSame(0, Permission::query()->where('name', $dilarang)->count(), $dilarang);
            $this->assertNotContains($dilarang, $this->izin('operator'));
        }
    }

    public function test_every_point_permission_exists_and_the_seeder_is_repeatable(): void
    {
        $this->seed(PeranDanIzinSeeder::class);

        foreach (['Create:CatatanPrestasi', 'Create:SaldoAwalPoin', 'ViewAny:AturanPoin', 'View:AturanPoin', 'Create:AturanPoin', 'Update:AturanPoin'] as $izin) {
            $this->assertSame(1, Permission::query()->where('name', $izin)->count(), $izin);
        }

        $this->assertNull(Role::query()->where('name', 'bk')->first());
        $this->assertNull(Role::query()->where('name', 'pembina_kesiswaan')->first());
    }

    public function test_an_operator_user_may_manage_point_rules_but_not_record_violations(): void
    {
        $operator = User::factory()->operator()->create();

        $this->assertTrue($operator->can('Create:AturanPoin'));
        $this->assertTrue($operator->can('Create:CatatanPrestasi'));
        $this->assertTrue($operator->can('Create:SaldoAwalPoin'));
        $this->assertFalse($operator->can('Create:CatatanPoin'));
    }
}
