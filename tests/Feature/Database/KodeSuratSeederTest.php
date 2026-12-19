<?php

namespace Tests\Feature\Database;

use App\Domains\Persuratan\Models\KodeSurat;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\KodeSuratSeeder;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class KodeSuratSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_membuat_kode_421_3_dengan_nama_sementara_dan_aktif(): void
    {
        $this->seed(KodeSuratSeeder::class);

        $kode = KodeSurat::query()->sole();
        $this->assertSame('421.3', $kode->kode);
        $this->assertSame('Nama klasifikasi belum diisi (ubah lewat Daftar Kode Surat)', $kode->nama);
        $this->assertTrue($kode->aktif);
    }

    public function test_dijalankan_berulang_tidak_membuat_baris_ganda(): void
    {
        $this->seed(KodeSuratSeeder::class);
        $this->seed(KodeSuratSeeder::class);

        $this->assertSame(1, KodeSurat::query()->count());
    }

    public function test_dijalankan_ulang_sesudah_operator_mengubah_nama_tidak_mengembalikan_nama_sementara(): void
    {
        $this->seed(KodeSuratSeeder::class);
        KodeSurat::query()->sole()->update(['nama' => 'Kurikulum dan Pembelajaran']);

        $this->seed(KodeSuratSeeder::class);

        $kode = KodeSurat::query()->sole();
        $this->assertSame('Kurikulum dan Pembelajaran', $kode->nama);
        $this->assertTrue($kode->aktif);
    }

    public function test_tidak_menimpa_nama_yang_sudah_diubah_maupun_status_nonaktif(): void
    {
        KodeSurat::factory()->nonaktif()->create(['kode' => '421.3', 'nama' => 'Pengelolaan Kurikulum']);

        $this->seed(KodeSuratSeeder::class);

        $kode = KodeSurat::query()->sole();
        $this->assertSame('Pengelolaan Kurikulum', $kode->nama);
        $this->assertFalse($kode->aktif);
    }

    /**
     * PeranDanIzinSeeder dijalankan lebih dulu karena DatabaseSeeder memakai
     * WithoutModelEvents: pada basis data kosong, izin yang baru dibuat belum
     * terbaca saat diberikan ke operator (temuan lama, bukan dari seeder ini).
     */
    public function test_seeder_dipanggil_database_seeder(): void
    {
        $this->seed(PeranDanIzinSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1, KodeSurat::query()->where('kode', '421.3')->count());
    }
}
