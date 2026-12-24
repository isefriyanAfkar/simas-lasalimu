<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Models\Kunjungan;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Pemeriksaan pemakaian oleh perpustakaan (pinjaman dan kelompok_pinjaman)
 * sebelum rombel atau tahun ajaran dihapus: pesan "sudah dipakai oleh N ...",
 * bukan galat foreign key 1451.
 */
class PemakaianPerpustakaanTest extends TestCase
{
    use LazilyRefreshDatabase;

    private TahunAjaran $tahunAjaran;

    private TahunAjaran $lain;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);

        $this->tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->lain = TahunAjaran::factory()->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24']);
        $this->rombel = Rombel::factory()->for($this->lain)->create();
    }

    public function test_tahun_ajaran_tanpa_rombel_yang_dipakai_pinjaman_ptk_ditolak_dengan_pesan(): void
    {
        Pinjaman::factory()->untukPtk()->create(['tahun_ajaran_id' => $this->tahunAjaran->id]);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 1 pinjaman perpustakaan dan tidak bisa dihapus.');
    }

    public function test_tahun_ajaran_menyebut_pinjaman_dan_kelompok_pinjam_massal(): void
    {
        Pinjaman::factory()->untukPtk()->count(2)->create(['tahun_ajaran_id' => $this->tahunAjaran->id]);
        KelompokPinjaman::factory()->create(['rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->tahunAjaran->id]);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 2 pinjaman perpustakaan dan 1 kelompok pinjam massal dan tidak bisa dihapus.');
    }

    public function test_tahun_ajaran_yang_hanya_dipakai_kelompok_ditolak(): void
    {
        KelompokPinjaman::factory()->create(['rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->tahunAjaran->id]);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 1 kelompok pinjam massal dan tidak bisa dihapus.');
    }

    public function test_rombel_yang_dipakai_pinjaman_ditolak_dengan_pesan(): void
    {
        Pinjaman::factory()->count(2)->create(['rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->lain->id]);

        $this->assertRombelDitolak("Rombel {$this->rombel->nama} sudah dipakai oleh 2 pinjaman perpustakaan dan tidak bisa dihapus.");
    }

    public function test_rombel_yang_dipakai_kelompok_ditolak_dengan_pesan(): void
    {
        KelompokPinjaman::factory()->create(['rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->lain->id]);

        $this->assertRombelDitolak("Rombel {$this->rombel->nama} sudah dipakai oleh 1 kelompok pinjam massal dan tidak bisa dihapus.");
    }

    public function test_rombel_yang_dipakai_kunjungan_ditolak_dengan_pesan(): void
    {
        Kunjungan::factory()->count(2)->create(['rombel_id' => $this->rombel->id]);

        $this->assertRombelDitolak("Rombel {$this->rombel->nama} sudah dipakai oleh 2 kunjungan perpustakaan dan tidak bisa dihapus.");
    }

    public function test_rombel_menyebut_pinjaman_dan_kunjungan_sekaligus(): void
    {
        Pinjaman::factory()->create(['rombel_id' => $this->rombel->id, 'tahun_ajaran_id' => $this->lain->id]);
        Kunjungan::factory()->create(['rombel_id' => $this->rombel->id]);

        $this->assertRombelDitolak("Rombel {$this->rombel->nama} sudah dipakai oleh 1 pinjaman perpustakaan dan 1 kunjungan perpustakaan dan tidak bisa dihapus.");
    }

    public function test_tahun_ajaran_yang_hanya_dipakai_kunjungan_ptk_ditolak(): void
    {
        Kunjungan::factory()->untukPtk()->create(['tahun_ajaran_id' => $this->tahunAjaran->id]);

        $this->assertTahunAjaranDitolak('Tahun ajaran 2026/2027 sudah dipakai oleh 1 kunjungan perpustakaan dan tidak bisa dihapus.');
    }

    public function test_yang_tidak_dipakai_tetap_terhapus_walau_lainnya_punya_pinjaman(): void
    {
        $lainnya = Rombel::factory()->for($this->lain)->create(['penanda' => 'B']);
        Pinjaman::factory()->create(['rombel_id' => $lainnya->id, 'tahun_ajaran_id' => $this->lain->id]);

        app(TahunAjaranService::class)->delete(User::factory()->superAdmin()->create(), $this->tahunAjaran);
        $this->assertNull(TahunAjaran::query()->find($this->tahunAjaran->id));

        $bebas = Rombel::factory()->for($this->lain)->create(['penanda' => 'C']);
        app(RombelService::class)->delete($bebas);
        $this->assertNull(Rombel::query()->find($bebas->id));
    }

    private function assertTahunAjaranDitolak(string $pesan): void
    {
        try {
            app(TahunAjaranService::class)->delete(User::factory()->superAdmin()->create(), $this->tahunAjaran);
            $this->fail('Tahun ajaran dengan pinjaman terhapus.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }

        $this->assertNotNull(TahunAjaran::query()->find($this->tahunAjaran->id));
    }

    private function assertRombelDitolak(string $pesan): void
    {
        try {
            app(RombelService::class)->delete($this->rombel);
            $this->fail('Rombel dengan pinjaman terhapus.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }

        $this->assertNotNull(Rombel::query()->find($this->rombel->id));
    }
}
