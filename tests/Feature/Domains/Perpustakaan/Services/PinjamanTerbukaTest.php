<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\PinjamanTerbuka;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * P-18: daftar belum kembali (per rombel dari rombel_id tersimpan, per PTK,
 * semua tahun ajaran), tanda lewat jatuh tempo, dan daftar yang
 * dikembalikan hari ini. Hari ini dibekukan pada 21 Desember 2026.
 */
class PinjamanTerbukaTest extends TestCase
{
    use LazilyRefreshDatabase;

    private TahunAjaran $tahunAjaran;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');

        $this->tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $this->tahunAjaran);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
    }

    public function test_belum_kembali_hanya_memuat_yang_dipinjam_dari_semua_jenis(): void
    {
        $perorangan = Pinjaman::factory()->create(['rombel_id' => $this->rombel->getKey(), 'tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
        $ptk = Pinjaman::factory()->untukPtk()->create();
        $massal = Pinjaman::factory()->create(['jenis' => JenisPinjaman::SiswaMassal, 'rombel_id' => $this->rombel->getKey(), 'tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
        Pinjaman::factory()->kembali()->create();
        Pinjaman::factory()->hilang()->create();

        $id = $this->terbuka()->queryBelumKembali()->pluck('id')->map(fn (mixed $nilai): int => (int) $nilai)->sort()->values()->all();

        $this->assertSame(collect([$perorangan, $ptk, $massal])->map(fn (Pinjaman $pinjaman): int => (int) $pinjaman->getKey())->sort()->values()->all(), $id);
    }

    public function test_rombel_dibaca_dari_rombel_id_tersimpan_walau_siswa_sudah_pindah(): void
    {
        $pinjaman = Pinjaman::factory()->create(['rombel_id' => $this->rombel->getKey(), 'tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
        $rombelBaru = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
        PenempatanRombel::query()->create(['siswa_id' => $pinjaman->siswa_id, 'rombel_id' => $rombelBaru->getKey(), 'tahun_ajaran_id' => $this->tahunAjaran->getKey()]);

        $lama = $this->terbuka()->queryBelumKembali()->where('rombel_id', $this->rombel->getKey())->count();
        $baru = $this->terbuka()->queryBelumKembali()->where('rombel_id', $rombelBaru->getKey())->count();

        $this->assertSame(1, $lama);
        $this->assertSame(0, $baru);
    }

    public function test_pinjaman_tahun_ajaran_lama_tetap_tampil_sesudah_tahun_ajaran_berganti(): void
    {
        $pinjamanLama = Pinjaman::factory()->create(['rombel_id' => $this->rombel->getKey(), 'tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
        $baru = app(TahunAjaranService::class)->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $baru);

        $this->assertSame([(int) $pinjamanLama->getKey()], $this->terbuka()->queryBelumKembali()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        $this->assertSame([(int) $this->tahunAjaran->getKey() => '2026/2027'], $this->terbuka()->pilihanTahunAjaran());
        $this->assertSame([(int) $this->rombel->getKey() => $this->rombel->nama.' (2026/2027)'], $this->terbuka()->pilihanRombel());
    }

    public function test_lewat_jatuh_tempo_bila_jatuh_tempo_sebelum_hari_ini(): void
    {
        $lewat = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-20']);
        $hariIni = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-21']);
        $nanti = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-22']);

        $this->assertTrue($this->terbuka()->lewatJatuhTempo($lewat));
        $this->assertFalse($this->terbuka()->lewatJatuhTempo($hariIni));
        $this->assertFalse($this->terbuka()->lewatJatuhTempo($nanti));
        $this->assertSame(
            [(int) $lewat->getKey()],
            $this->terbuka()->hanyaLewatJatuhTempo($this->terbuka()->queryBelumKembali())->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        );
    }

    public function test_dikembalikan_hari_ini_hanya_yang_kembali_pada_hari_ini(): void
    {
        $hariIni = Pinjaman::factory()->kembali('2026-12-21')->create();
        Pinjaman::factory()->kembali('2026-12-20')->create();
        Pinjaman::factory()->create();
        Pinjaman::factory()->hilang()->create();

        $this->assertSame([(int) $hariIni->getKey()], $this->terbuka()->queryDikembalikanHariIni()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    public function test_pilihan_rombel_dan_tahun_ajaran_kosong_tanpa_pinjaman_terbuka(): void
    {
        Pinjaman::factory()->kembali()->create();

        $this->assertSame([], $this->terbuka()->pilihanRombel());
        $this->assertSame([], $this->terbuka()->pilihanTahunAjaran());
    }

    private function terbuka(): PinjamanTerbuka
    {
        return app(PinjamanTerbuka::class);
    }
}
