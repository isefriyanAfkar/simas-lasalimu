<?php

namespace Tests\Feature\Domains\Persuratan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Services\PetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * PetugasPersuratan: satu-satunya sumber hak persuratan. Petugas dipilih di
 * Pengaturan Sekolah (guru atau tendik aktif), tanpa peran Spatie.
 */
class PetugasPersuratanTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_ptk_yang_dipilih_dan_aktif_adalah_petugas_guru_maupun_tendik(): void
    {
        $guru = Ptk::factory()->create();
        $tendik = Ptk::factory()->tendik()->create();
        $lain = Ptk::factory()->create();
        $this->aturPetugas([$guru, $tendik]);

        $this->assertTrue($this->service()->adalahPetugas($guru));
        $this->assertTrue($this->service()->adalahPetugas($tendik));
        $this->assertFalse($this->service()->adalahPetugas($lain));
    }

    public function test_petugas_yang_sudah_tidak_aktif_bukan_petugas_lagi(): void
    {
        $guru = Ptk::factory()->create();
        $this->aturPetugas([$guru]);
        $guru->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        $this->assertFalse($this->service()->adalahPetugas($guru->refresh()));
        $this->assertFalse($this->service()->akunAdalahPetugas($guru->user->refresh()));
    }

    public function test_akun_petugas_harus_aktif_dan_punya_ptk_petugas(): void
    {
        $tendik = Ptk::factory()->tendik()->create();
        $nonaktif = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$tendik, $nonaktif]);
        $nonaktif->user->update(['status_aktif' => false]);

        $this->assertTrue($this->service()->akunAdalahPetugas($tendik->user->refresh()));
        $this->assertFalse($this->service()->akunAdalahPetugas($nonaktif->user->refresh()));
        $this->assertFalse($this->service()->akunAdalahPetugas(User::factory()->operator()->create()));
    }

    public function test_ada_petugas_menghitung_hanya_petugas_berakun_aktif(): void
    {
        $nonaktif = Ptk::factory()->tendik()->create();
        $aktif = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$nonaktif]);
        $nonaktif->user->update(['status_aktif' => false]);
        $this->assertFalse($this->service()->adaPetugas());

        $this->aturPetugas([$nonaktif, $aktif]);
        $this->assertTrue($this->service()->adaPetugas());
    }

    public function test_ada_petugas_hanya_bila_ada_yang_aktif(): void
    {
        $this->assertFalse($this->service()->adaPetugas());

        $tendik = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$tendik]);
        $this->assertTrue($this->service()->adaPetugas());

        $tendik->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);
        $this->assertFalse($this->service()->adaPetugas());
    }

    public function test_register_boleh_dilihat_petugas_operator_super_admin_dan_kepala_sekolah(): void
    {
        $petugas = Ptk::factory()->tendik()->create();
        $kepalaSekolah = Ptk::factory()->create();
        $this->aturPetugas([$petugas], $kepalaSekolah);

        $this->assertTrue($this->service()->bolehMelihatRegister($petugas->user->refresh()));
        $this->assertTrue($this->service()->bolehMelihatRegister(User::factory()->operator()->create()));
        $this->assertTrue($this->service()->bolehMelihatRegister(User::factory()->superAdmin()->create()));
        $this->assertTrue($this->service()->bolehMelihatRegister($kepalaSekolah->user->refresh()));
    }

    public function test_register_tidak_dilihat_guru_tendik_dan_akun_lain_yang_bukan_petugas(): void
    {
        $petugas = Ptk::factory()->tendik()->create();
        $nonaktif = Ptk::factory()->tendik()->create();
        $this->aturPetugas([$petugas, $nonaktif]);
        $nonaktif->user->update(['status_aktif' => false]);

        $this->assertFalse($this->service()->bolehMelihatRegister(Ptk::factory()->create()->user));
        $this->assertFalse($this->service()->bolehMelihatRegister(Ptk::factory()->tendik()->create()->user));
        $this->assertFalse($this->service()->bolehMelihatRegister(User::factory()->create()));
        $this->assertFalse($this->service()->bolehMelihatRegister($nonaktif->user->refresh()));
    }

    public function test_foundation_tidak_memakai_kelas_persuratan(): void
    {
        foreach (['app/Domains/Foundation/Models/User.php', 'app/Domains/Foundation/Services/AksesPanelGuru.php'] as $berkas) {
            $this->assertDoesNotMatchRegularExpression('/^use App\\\\Domains\\\\Persuratan\\\\/m', (string) file_get_contents(base_path($berkas)), $berkas);
        }
    }

    /**
     * @param  list<Ptk>  $petugas
     */
    private function aturPetugas(array $petugas, ?Ptk $kepalaSekolah = null): void
    {
        app(PengaturanSekolahService::class)->simpan(User::factory()->superAdmin()->create(), [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'petugas_persuratan_ptk_ids' => array_map(fn (Ptk $ptk): int => (int) $ptk->getKey(), $petugas),
            'kepala_sekolah_ptk_id' => $kepalaSekolah?->getKey(),
        ]);
    }

    private function service(): PetugasPersuratan
    {
        return app(PetugasPersuratan::class);
    }
}
