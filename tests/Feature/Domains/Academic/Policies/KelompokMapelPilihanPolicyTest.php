<?php

namespace Tests\Feature\Domains\Academic\Policies;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class KelompokMapelPilihanPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_operator_may_do_everything(): void
    {
        $operator = User::factory()->operator()->create();
        $penugasan = KelompokMapelPilihan::factory()->create();

        $this->assertTrue($operator->can('viewAny', KelompokMapelPilihan::class));
        $this->assertTrue($operator->can('view', $penugasan));
        $this->assertTrue($operator->can('create', KelompokMapelPilihan::class));
        $this->assertTrue($operator->can('update', $penugasan));
        $this->assertTrue($operator->can('delete', $penugasan));
    }

    public function test_user_without_role_is_denied_everything(): void
    {
        $user = User::factory()->create();
        $penugasan = KelompokMapelPilihan::factory()->create();

        $this->assertFalse($user->can('viewAny', KelompokMapelPilihan::class));
        $this->assertFalse($user->can('view', $penugasan));
        $this->assertFalse($user->can('create', KelompokMapelPilihan::class));
        $this->assertFalse($user->can('update', $penugasan));
        $this->assertFalse($user->can('delete', $penugasan));
    }
}
