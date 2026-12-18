<?php

namespace Tests\Feature\Domains\People\Services;

use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Pembacaan NIP kepala sekolah lewat kontrak CalonKepalaSekolah.
 */
class KepalaSekolahDariPtkTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_nip_dibaca_dari_ptk(): void
    {
        $ptk = Ptk::factory()->create(['nip' => '196501011990031001']);

        $this->assertSame('196501011990031001', app(CalonKepalaSekolah::class)->nip($ptk->id));
    }

    public function test_nip_kosong_atau_ptk_tidak_ada_mengembalikan_null(): void
    {
        $tanpaNip = Ptk::factory()->create(['nip' => null]);

        $this->assertNull(app(CalonKepalaSekolah::class)->nip($tanpaNip->id));
        $this->assertNull(app(CalonKepalaSekolah::class)->nip(999999));
    }
}
