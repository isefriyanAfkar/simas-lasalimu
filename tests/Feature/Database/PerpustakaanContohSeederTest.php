<?php

namespace Tests\Feature\Database;

use App\Domains\Perpustakaan\Enums\JenisBuku;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Ebook;
use App\Domains\Perpustakaan\Services\StokBuku;
use Database\Seeders\PerpustakaanContohSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * PerpustakaanContohSeeder: data rekaan (bukan data asli) untuk mencoba
 * modul Perpustakaan di dev. Dijalankan tangan, tidak lewat
 * scripts/perbarui.sh, dan aman dijalankan berulang.
 */
class PerpustakaanContohSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_membuat_buku_dan_ebook_rekaan_dari_semua_jenis_buku(): void
    {
        $this->seed(PerpustakaanContohSeeder::class);

        $this->assertSame(8, Buku::query()->count());
        $this->assertSame(3, Ebook::query()->count());
        $this->assertEqualsCanonicalizing(
            array_map(fn (JenisBuku $jenis): string => $jenis->value, JenisBuku::cases()),
            Buku::query()->distinct()->pluck('jenis')->map(fn (JenisBuku $jenis): string => $jenis->value)->all(),
        );
    }

    public function test_semua_buku_rekaan_aktif_bertotal_positif_dan_belum_dipinjam(): void
    {
        $this->seed(PerpustakaanContohSeeder::class);

        $this->assertCount(8, Buku::query()->get());
        $this->assertCount(3, Ebook::query()->get());

        foreach (Buku::query()->get() as $buku) {
            $this->assertTrue($buku->aktif);
            $this->assertGreaterThan(0, $buku->jumlah_total);
            $this->assertSame(0, $buku->revisi_total);
            $this->assertSame($buku->jumlah_total, app(StokBuku::class)->tersedia($buku));
            $this->assertStringStartsWith('Contoh: ', $buku->judul);
        }

        foreach (Ebook::query()->get() as $ebook) {
            $this->assertTrue($ebook->aktif);
            $this->assertStringStartsWith('Contoh: ', $ebook->judul);
            $this->assertStringStartsWith('https://contoh.test/ebook/', $ebook->url);
        }
    }

    public function test_dijalankan_dua_kali_tidak_membuat_baris_ganda(): void
    {
        $this->seed(PerpustakaanContohSeeder::class);
        $this->seed(PerpustakaanContohSeeder::class);

        $this->assertSame(8, Buku::query()->count());
        $this->assertSame(3, Ebook::query()->count());
    }

    public function test_jalan_ulang_tidak_menimpa_perubahan_petugas(): void
    {
        $this->seed(PerpustakaanContohSeeder::class);
        $buku = Buku::query()->orderBy('id')->firstOrFail();
        $buku->update(['jumlah_total' => 77, 'revisi_total' => 3, 'aktif' => false]);

        $this->seed(PerpustakaanContohSeeder::class);

        $buku = $buku->fresh();
        $this->assertSame(77, $buku->jumlah_total);
        $this->assertSame(3, $buku->revisi_total);
        $this->assertFalse($buku->aktif);
    }
}
