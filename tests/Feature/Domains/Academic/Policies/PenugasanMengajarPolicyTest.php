<?php

namespace Tests\Feature\Domains\Academic\Policies;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PenugasanMengajarPolicyTest extends TestCase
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
        $penugasan = PenugasanMengajar::factory()->create();

        $this->assertTrue($operator->can('viewAny', PenugasanMengajar::class));
        $this->assertTrue($operator->can('view', $penugasan));
        $this->assertTrue($operator->can('create', PenugasanMengajar::class));
        $this->assertTrue($operator->can('update', $penugasan));
        $this->assertTrue($operator->can('delete', $penugasan));
    }

    public function test_user_without_role_is_denied_everything(): void
    {
        $user = User::factory()->create();
        $penugasan = PenugasanMengajar::factory()->create();

        $this->assertFalse($user->can('viewAny', PenugasanMengajar::class));
        $this->assertFalse($user->can('view', $penugasan));
        $this->assertFalse($user->can('create', PenugasanMengajar::class));
        $this->assertFalse($user->can('update', $penugasan));
        $this->assertFalse($user->can('delete', $penugasan));
    }
}
