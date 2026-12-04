<?php

namespace Tests\Feature\Domains\Academic\Policies;

use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Policies\PeriodeKhususPolicy;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PeriodeKhususPolicyTest extends TestCase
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
    public function test_super_admin_and_operator_manage_special_periods(Peran $peran): void
    {
        $user = User::factory()->create();
        $user->assignRole($peran->value);
        $periode = $this->periode();

        $this->assertTrue($user->can('viewAny', PeriodeKhusus::class));
        $this->assertTrue($user->can('view', $periode));
        $this->assertTrue($user->can('create', PeriodeKhusus::class));
        $this->assertTrue($user->can('update', $periode));
        $this->assertTrue($user->can('delete', $periode));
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

        $periode = $this->periode();

        $this->assertFalse($user->can('viewAny', PeriodeKhusus::class));
        $this->assertFalse($user->can('view', $periode));
        $this->assertFalse($user->can('create', PeriodeKhusus::class));
        $this->assertFalse($user->can('update', $periode));
        $this->assertFalse($user->can('delete', $periode));
    }

    public function test_the_policy_never_allows_bulk_deleting(): void
    {
        $this->assertFalse((new PeriodeKhususPolicy)->deleteAny(User::factory()->operator()->create()));
    }

    private function periode(): PeriodeKhusus
    {
        return PeriodeKhusus::query()->create(['nama' => 'Ramadan', 'tanggal_mulai' => '2027-02-08', 'tanggal_selesai' => '2027-03-09']);
    }
}
