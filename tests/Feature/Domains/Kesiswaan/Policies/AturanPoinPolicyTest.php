<?php

namespace Tests\Feature\Domains\Kesiswaan\Policies;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Policies\AturanPoinPolicy;
use Database\Seeders\AturanPoinSeeder;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AturanPoinPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->seed(AturanPoinSeeder::class);
    }

    private function aturan(string $kode): AturanPoin
    {
        return AturanPoin::query()->where('kode', $kode)->firstOrFail();
    }

    public function test_operator_may_view_create_and_update_but_not_delete(): void
    {
        $operator = User::factory()->operator()->create();
        $aturan = $this->aturan('I.A.1');

        $this->assertTrue($operator->can('viewAny', AturanPoin::class));
        $this->assertTrue($operator->can('view', $aturan));
        $this->assertTrue($operator->can('create', AturanPoin::class));
        $this->assertTrue($operator->can('update', $aturan));
        $this->assertFalse($operator->can('delete', $aturan));
        $this->assertFalse($operator->can('deleteAny', AturanPoin::class));
    }

    public function test_the_opening_balance_rule_cannot_be_updated_even_by_the_operator(): void
    {
        $operator = User::factory()->operator()->create();

        $this->assertFalse($operator->can('update', $this->aturan(AturanPoin::KODE_SALDO_AWAL)));
        $this->assertTrue($operator->can('view', $this->aturan(AturanPoin::KODE_SALDO_AWAL)));
    }

    /**
     * Super admin lolos semua kemampuan lewat Gate::before Shield, jadi
     * Policy diperiksa langsung: hapus tidak pernah ada.
     */
    public function test_the_policy_itself_never_allows_delete_and_refuses_the_opening_balance(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $kebijakan = new AturanPoinPolicy;

        $this->assertFalse($kebijakan->delete($superAdmin, $this->aturan('I.A.1')));
        $this->assertFalse($kebijakan->deleteAny($superAdmin));
        $this->assertFalse($kebijakan->update($superAdmin, $this->aturan(AturanPoin::KODE_SALDO_AWAL)));
    }

    public function test_other_roles_have_no_access(): void
    {
        $aturan = $this->aturan('I.A.1');

        foreach (['guru', 'petugas_presensi', 'perangkat_presensi', 'tendik', 'siswa', 'wali'] as $peran) {
            $akun = User::factory()->create();
            $akun->assignRole($peran);

            $this->assertFalse($akun->can('viewAny', AturanPoin::class), $peran);
            $this->assertFalse($akun->can('view', $aturan), $peran);
            $this->assertFalse($akun->can('create', AturanPoin::class), $peran);
            $this->assertFalse($akun->can('update', $aturan), $peran);
        }
    }
}
