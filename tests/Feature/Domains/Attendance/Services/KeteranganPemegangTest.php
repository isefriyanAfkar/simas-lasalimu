<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Services\KeteranganPemegang;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Keterangan PTK pada pesan dan layar presensi mengikuti jenis PTK
 * (Guru atau Tendik). Kolom jenis_ptk wajib terisi, jadi tidak ada
 * keterangan cadangan untuk jenis kosong.
 */
class KeteranganPemegangTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_keterangan_ptk_jenis_guru_adalah_guru(): void
    {
        $ptk = Ptk::factory()->create(['user_id' => User::factory()->create(['name' => 'Hafida'])->id, 'gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.']);

        $this->assertSame('Guru', $this->keterangan()->keterangan($ptk));
        $this->assertSame('Dra. Hafida, S.Pd. (Guru)', $this->keterangan()->lengkap($ptk));
    }

    public function test_keterangan_ptk_jenis_tendik_adalah_tendik(): void
    {
        $ptk = Ptk::factory()->tendik()->create(['user_id' => User::factory()->create(['name' => 'Rahmat'])->id, 'gelar_depan' => null, 'gelar_belakang' => null]);

        $this->assertSame('Tendik', $this->keterangan()->keterangan($ptk));
        $this->assertSame('Rahmat (Tendik)', $this->keterangan()->lengkap($ptk));
    }

    private function keterangan(): KeteranganPemegang
    {
        return app(KeteranganPemegang::class);
    }
}
