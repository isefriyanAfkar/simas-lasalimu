<?php

namespace Tests\Feature\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Guru Pengganti: operator dan petugas presensi (piket) melihat, menunjuk,
 * dan membatalkan penunjukan; penunjukan tidak pernah diubah.
 */
class PenggantianGuruPolicyTest extends TestCase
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
    public function test_operator_dan_piket_menunjuk_dan_membatalkan_tetapi_tidak_mengubah(Peran $peran): void
    {
        $user = User::factory()->create();
        $user->assignRole($peran->value);
        $penggantian = PenggantianGuru::factory()->create();

        $this->assertTrue($user->can('viewAny', PenggantianGuru::class));
        $this->assertTrue($user->can('view', $penggantian));
        $this->assertTrue($user->can('create', PenggantianGuru::class));
        $this->assertTrue($user->can('delete', $penggantian));
        $this->assertFalse($user->can('update', $penggantian));
        $this->assertFalse($user->can('deleteAny', PenggantianGuru::class));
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
    public function test_perangkat_guru_dan_pengguna_tanpa_role_tidak_melihat_penunjukan(?Peran $peran): void
    {
        $user = User::factory()->create();

        if ($peran !== null) {
            $user->assignRole($peran->value);
        }

        $penggantian = PenggantianGuru::factory()->create();

        $this->assertFalse($user->can('viewAny', PenggantianGuru::class));
        $this->assertFalse($user->can('view', $penggantian));
        $this->assertFalse($user->can('create', PenggantianGuru::class));
        $this->assertFalse($user->can('delete', $penggantian));
    }

    public function test_super_admin_lolos_lewat_shield(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Peran::SuperAdmin->value);

        $this->assertTrue($user->can('create', PenggantianGuru::class));
    }
}
