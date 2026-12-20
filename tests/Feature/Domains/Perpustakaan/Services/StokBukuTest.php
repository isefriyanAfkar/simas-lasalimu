<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\BukuService;
use App\Domains\Perpustakaan\Services\StokBuku;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * P-23: tersedia = total − dipinjam − hilang yang dinyatakan SESUDAH total
 * terakhir dicatat. Stok tidak pernah disimpan.
 */
class StokBukuTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->rombel = Rombel::factory()->create();
    }

    public function test_tanpa_pinjaman_tersedia_sama_dengan_total(): void
    {
        $buku = Buku::factory()->total(10)->create();

        $this->assertSame(10, $this->stok()->tersedia($buku));
    }

    public function test_pinjaman_dipinjam_mengurangi_dan_yang_sudah_kembali_tidak(): void
    {
        $buku = Buku::factory()->total(10)->create();
        $this->pinjaman($buku, 2);
        $this->pinjaman($buku, 3, 'kembali');

        $this->assertSame(8, $this->stok()->tersedia($buku));
    }

    public function test_buku_hilang_yang_dicatat_pada_revisi_berlaku_mengurangi_tersedia(): void
    {
        $buku = Buku::factory()->total(10)->create();
        $this->pinjaman($buku, 2);
        $this->assertSame(8, $this->stok()->tersedia($buku));

        $this->pinjaman($buku, 1, 'hilang', 0);

        $this->assertSame(7, $this->stok()->tersedia($buku));
    }

    public function test_total_dicatat_ulang_sesudahnya_tidak_memotong_hilang_itu_lagi(): void
    {
        $buku = Buku::factory()->total(10)->create();
        $this->pinjaman($buku, 2);
        $this->pinjaman($buku, 1, 'hilang', 0);
        $this->assertSame(7, $this->stok()->tersedia($buku));

        $petugas = $this->petugas();
        app(BukuService::class)->catatUlangTotal($petugas, $buku, 9);

        $this->assertSame(7, $this->stok()->tersedia($buku->refresh()));
        $this->assertNotSame(6, $this->stok()->tersedia($buku));
    }

    public function test_hilang_yang_dinyatakan_sesudah_total_dicatat_ulang_mengurangi_lagi(): void
    {
        $buku = Buku::factory()->total(10)->create();
        $this->pinjaman($buku, 1, 'hilang', 0);
        app(BukuService::class)->catatUlangTotal($this->petugas(), $buku, 9);
        $buku->refresh();
        $this->assertSame(9, $this->stok()->tersedia($buku));

        $this->pinjaman($buku, 1, 'hilang', $buku->revisi_total);

        $this->assertSame(8, $this->stok()->tersedia($buku));
    }

    public function test_dengan_hitungan_sama_dengan_tersedia_per_buku_dan_hanya_menghitung_buku_sendiri(): void
    {
        $a = Buku::factory()->total(10)->create();
        $b = Buku::factory()->total(5)->create();
        $this->pinjaman($a, 2);
        $this->pinjaman($a, 1, 'hilang', 0);
        $this->pinjaman($b, 1);

        $hasil = $this->stok()->denganHitungan(Buku::query()->orderBy('id'))->get();

        $this->assertSame([7, 4], $hasil->map(fn (Buku $buku): int => $this->stok()->tersediaDari($buku))->all());
        $this->assertSame([2, 1], $hasil->map(fn (Buku $buku): int => (int) $buku->getAttribute('sedang_dipinjam'))->all());
        $this->assertSame([1, 0], $hasil->map(fn (Buku $buku): int => (int) $buku->getAttribute('hilang_belum_terserap'))->all());
    }

    public function test_hasil_boleh_negatif_karena_stok_lama_tidak_dipercaya(): void
    {
        $buku = Buku::factory()->total(1)->create();
        $this->pinjaman($buku, 3);

        $this->assertSame(-2, $this->stok()->tersedia($buku));
    }

    public function test_pinjaman_ptk_ikut_dihitung(): void
    {
        $buku = Buku::factory()->bukuGuru()->total(4)->create();
        Pinjaman::factory()->untukPtk()->for($buku)->create();

        $this->assertSame(3, $this->stok()->tersedia($buku));
    }

    private function stok(): StokBuku
    {
        return new StokBuku;
    }

    private function pinjaman(Buku $buku, int $jumlah, string $keadaan = 'dipinjam', int $revisi = 0): void
    {
        $pabrik = Pinjaman::factory()->count($jumlah)->for($buku)->state(['rombel_id' => $this->rombel->getKey(), 'tahun_ajaran_id' => $this->rombel->tahun_ajaran_id]);

        match ($keadaan) {
            'kembali' => $pabrik->kembali()->create(),
            'hilang' => $pabrik->hilang($revisi)->create(),
            default => $pabrik->create(),
        };
    }

    private function petugas(): User
    {
        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        return $tendik->user;
    }
}
