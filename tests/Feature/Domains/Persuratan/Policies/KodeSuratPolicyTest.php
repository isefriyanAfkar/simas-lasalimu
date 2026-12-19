<?php

namespace Tests\Feature\Domains\Persuratan\Policies;

use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Policies\KodeSuratPolicy;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Kode surat dikelola operator (dan super admin lewat Gate::before).
 * Petugas persuratan dan guru tidak mengelola kode.
 */
class KodeSuratPolicyTest extends TestCase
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
    public static function peran(): array
    {
        return [
            'super_admin' => ['superAdmin'],
            'operator' => ['operator'],
        ];
    }

    #[DataProvider('peran')]
    public function test_super_admin_dan_operator_boleh_melihat_membuat_mengubah_dan_menghapus(string $state): void
    {
        $user = User::factory()->{$state}()->create();
        $kode = KodeSurat::factory()->create();

        $this->assertTrue($user->can('viewAny', KodeSurat::class));
        $this->assertTrue($user->can('view', $kode));
        $this->assertTrue($user->can('create', KodeSurat::class));
        $this->assertTrue($user->can('update', $kode));
        $this->assertTrue($user->can('delete', $kode));
    }

    public function test_izin_kode_surat_dimiliki_operator(): void
    {
        $operator = User::factory()->operator()->create();

        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $aksi) {
            $this->assertTrue($operator->hasPermissionTo("{$aksi}:KodeSurat"), "{$aksi}:KodeSurat");
        }
    }

    public function test_guru_dan_petugas_persuratan_tidak_mengelola_kode(): void
    {
        $kode = KodeSurat::factory()->create();
        $guru = Ptk::factory()->create()->user;
        $tendik = Ptk::factory()->tendik()->create()->user;
        $tanpaPeran = User::factory()->create();

        foreach ([$guru, $tendik, $tanpaPeran] as $user) {
            $this->assertFalse($user->can('viewAny', KodeSurat::class));
            $this->assertFalse($user->can('view', $kode));
            $this->assertFalse($user->can('create', KodeSurat::class));
            $this->assertFalse($user->can('update', $kode));
            $this->assertFalse($user->can('delete', $kode));
        }
    }

    public function test_hapus_massal_tidak_pernah_diizinkan(): void
    {
        $policy = new KodeSuratPolicy;

        $this->assertFalse($policy->deleteAny(User::factory()->operator()->create()));
        $this->assertFalse($policy->deleteAny(User::factory()->superAdmin()->create()));
    }
}
