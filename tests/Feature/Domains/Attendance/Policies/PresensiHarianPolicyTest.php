<?php

namespace Tests\Feature\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PresensiHarianPolicyTest extends TestCase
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
            'operator' => [Peran::Operator],
            'petugas presensi' => [Peran::PetugasPresensi],
        ];
    }

    #[DataProvider('pengelola')]
    public function test_operator_and_petugas_see_record_by_hand_and_correct(Peran $peran): void
    {
        $user = User::factory()->create();
        $user->assignRole($peran->value);
        $rekap = PresensiHarian::factory()->create();

        $this->assertTrue($user->can('viewAny', PresensiHarian::class));
        $this->assertTrue($user->can('view', $rekap));
        $this->assertTrue($user->can('create', PresensiHarian::class));
        $this->assertTrue($user->can('update', $rekap));
        $this->assertFalse($user->can('delete', $rekap));
    }

    /**
     * @return array<string, array{Peran|null}>
     */
    public static function bukanPengelola(): array
    {
        return [
            'perangkat presensi' => [Peran::PerangkatPresensi],
            'guru' => [Peran::Guru],
            'tanpa role' => [null],
        ];
    }

    #[DataProvider('bukanPengelola')]
    public function test_a_device_a_teacher_and_a_user_without_role_may_not(?Peran $peran): void
    {
        $user = User::factory()->create();

        if ($peran !== null) {
            $user->assignRole($peran->value);
        }

        $rekap = PresensiHarian::factory()->create();

        $this->assertFalse($user->can('viewAny', PresensiHarian::class));
        $this->assertFalse($user->can('create', PresensiHarian::class));
        $this->assertFalse($user->can('update', $rekap));
    }
}
