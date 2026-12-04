<?php

namespace Tests\Feature\Domains\Academic\Policies;

use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Policies\PolaJamPolicy;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PolaJamPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    /**
     * @return array<string, array{Peran}>
     */
    public static function pengelola(): array
    {
        return [
            'super_admin' => [Peran::SuperAdmin],
            'operator' => [Peran::Operator],
        ];
    }

    #[DataProvider('pengelola')]
    public function test_super_admin_and_operator_manage_lesson_time_patterns(Peran $peran): void
    {
        $user = User::factory()->create();
        $user->assignRole($peran->value);
        $pola = PolaJam::factory()->create();

        $this->assertTrue($user->can('viewAny', PolaJam::class));
        $this->assertTrue($user->can('view', $pola));
        $this->assertTrue($user->can('create', PolaJam::class));
        $this->assertTrue($user->can('update', $pola));
        $this->assertTrue($user->can('delete', $pola));
    }

    /**
     * @return array<string, array{Peran|null}>
     */
    public static function bukanPengelola(): array
    {
        return [
            'petugas presensi' => [Peran::PetugasPresensi],
            'perangkat presensi' => [Peran::PerangkatPresensi],
            'guru' => [Peran::Guru],
            'tanpa role' => [null],
        ];
    }

    #[DataProvider('bukanPengelola')]
    public function test_other_roles_are_denied_everything(?Peran $peran): void
    {
        $user = User::factory()->create();

        if ($peran !== null) {
            $user->assignRole($peran->value);
        }

        $pola = PolaJam::factory()->create();

        $this->assertFalse($user->can('viewAny', PolaJam::class));
        $this->assertFalse($user->can('view', $pola));
        $this->assertFalse($user->can('create', PolaJam::class));
        $this->assertFalse($user->can('update', $pola));
        $this->assertFalse($user->can('delete', $pola));
    }

    /**
     * Patterns are deleted one at a time, after PolaJamService checks
     * whether one is still used.
     */
    public function test_the_policy_never_allows_bulk_deleting(): void
    {
        $this->assertFalse((new PolaJamPolicy)->deleteAny(User::factory()->operator()->create()));
    }
}
