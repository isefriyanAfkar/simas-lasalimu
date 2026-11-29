<?php

namespace Tests\Feature\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KartuPresensiPolicyTest extends TestCase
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
    public function test_operator_and_petugas_manage_cards_but_never_delete_them(Peran $peran): void
    {
        $user = User::factory()->create();
        $user->assignRole($peran->value);
        $kartu = KartuPresensi::factory()->create();

        $this->assertTrue($user->can('viewAny', KartuPresensi::class));
        $this->assertTrue($user->can('view', $kartu));
        $this->assertTrue($user->can('create', KartuPresensi::class));
        $this->assertTrue($user->can('update', $kartu));
        $this->assertFalse($user->can('delete', $kartu));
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
    public function test_a_device_a_teacher_and_a_user_without_role_see_no_card(?Peran $peran): void
    {
        $user = User::factory()->create();

        if ($peran !== null) {
            $user->assignRole($peran->value);
        }

        $kartu = KartuPresensi::factory()->create();

        $this->assertFalse($user->can('viewAny', KartuPresensi::class));
        $this->assertFalse($user->can('view', $kartu));
        $this->assertFalse($user->can('create', KartuPresensi::class));
        $this->assertFalse($user->can('update', $kartu));
    }
}
