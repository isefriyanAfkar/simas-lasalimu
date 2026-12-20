<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * P-1: Petugas Perpustakaan adalah PTK aktif (guru atau tendik) yang idnya
 * ada di pengaturan, dengan akun aktif. Tanpa peran Spatie.
 */
class PetugasPerpustakaanTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_guru_dan_tendik_aktif_yang_dipilih_adalah_petugas(): void
    {
        $guru = Ptk::factory()->create();
        $tendik = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$guru, $tendik]);

        $this->assertTrue($this->service()->adalahPetugas($guru));
        $this->assertTrue($this->service()->adalahPetugas($tendik));
        $this->assertTrue($this->service()->akunAdalahPetugas($guru->user));
        $this->assertTrue($this->service()->akunAdalahPetugas($tendik->user));
        $this->assertTrue($this->service()->adaPetugas());
    }

    public function test_ptk_yang_tidak_dipilih_bukan_petugas(): void
    {
        $this->aturPetugas([Ptk::factory()->tendik()->create()]);
        $lain = Ptk::factory()->tendik()->create();

        $this->assertFalse($this->service()->adalahPetugas($lain));
        $this->assertFalse($this->service()->akunAdalahPetugas($lain->user));
    }

    public function test_petugas_yang_ptk_nonaktif_bukan_petugas(): void
    {
        $petugas = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$petugas]);
        $petugas->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        $this->assertFalse($this->service()->adalahPetugas($petugas->refresh()));
        $this->assertFalse($this->service()->akunAdalahPetugas($petugas->user));
        $this->assertFalse($this->service()->adaPetugas());
    }

    public function test_petugas_yang_akunnya_nonaktif_bukan_petugas(): void
    {
        $petugas = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$petugas]);
        $petugas->user->update(['status_aktif' => false]);

        $this->assertFalse($this->service()->akunAdalahPetugas($petugas->user->refresh()));
        $this->assertFalse($this->service()->adaPetugas());
    }

    public function test_ada_petugas_benar_bila_masih_ada_petugas_dengan_akun_aktif(): void
    {
        $nonaktif = Ptk::factory()->tendik()->create();
        $aktif = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$nonaktif, $aktif]);
        $nonaktif->user->update(['status_aktif' => false]);

        $this->assertTrue($this->service()->adaPetugas());
    }

    public function test_akun_tanpa_ptk_bukan_petugas(): void
    {
        $this->aturPetugas([Ptk::factory()->create()]);

        $this->assertFalse($this->service()->akunAdalahPetugas(User::factory()->create()));
    }

    public function test_tanpa_petugas_terpilih_ada_petugas_salah(): void
    {
        $this->aturPetugas([]);

        $this->assertFalse($this->service()->adaPetugas());
    }

    /**
     * @param  list<Ptk>  $petugas
     */
    private function aturPetugas(array $petugas): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = array_map(fn (Ptk $ptk): int => (int) $ptk->getKey(), $petugas);
        $pengaturan->save();
    }

    private function service(): PetugasPerpustakaan
    {
        return new PetugasPerpustakaan;
    }
}
