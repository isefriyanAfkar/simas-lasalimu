<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Penjaga di Tests\TestCase: test tidak berjalan bila database koneksi
 * bawaan menurut konfigurasi (url koneksi didahulukan atas kolom database)
 * namanya tidak berakhiran _test atau _test_<angka>, dan penjagaan terjadi
 * sebelum trait database memigrasi atau menulis apa pun.
 */
class PenjagaDatabaseUjiTest extends TestCase
{
    public function test_nama_database_yang_sah_dan_yang_palsu(): void
    {
        foreach ([
            'simas_lasalimu_test' => true, 'simas_lasalimu_test_3' => true, 'simas_lasalimu_test_test_3' => true,
            'simas_lasalimu_dev' => false, 'simas_lasalimu' => false, 'test' => false, '_test' => false,
            'simas_lasalimu_testing' => false, 'simas_lasalimu_test_x' => false, '' => false,
        ] as $nama => $sah) {
            $this->assertSame($sah, TestCase::namaDatabaseUji((string) $nama), (string) $nama);
        }
    }

    public function test_database_bernama_dev_ditolak_tanpa_menyentuh_database(): void
    {
        $pesan = $this->pesanPenjaga(['database' => 'simas_lasalimu_dev', 'url' => '']);

        $this->assertSame(
            'Test ini hanya boleh berjalan di database yang namanya berakhiran _test atau _test_<angka>, tetapi koneksi percobaan_penjaga memakai database "simas_lasalimu_dev". Perbaiki DB_DATABASE dan DB_URL di phpunit.xml (beri force="true"), lalu jalankan lagi.',
            $pesan,
        );
        $this->assertArrayNotHasKey('percobaan_penjaga', DB::getConnections(), 'Penjaga membuka koneksi database.');
    }

    public function test_url_koneksi_didahulukan_atas_nama_database_di_konfigurasi(): void
    {
        $pesan = $this->pesanPenjaga([
            'database' => 'simas_lasalimu_test',
            'url' => 'mariadb://pengguna:rahasia@127.0.0.1:3306/simas_lasalimu?charset=utf8mb4',
        ]);

        $this->assertStringContainsString('database "simas_lasalimu"', (string) $pesan, 'Url koneksi tidak diperiksa.');
    }

    public function test_url_dengan_nama_uji_dan_nama_paratest_diterima(): void
    {
        foreach ([
            ['database' => 'x_dev', 'url' => 'mariadb://u:p@127.0.0.1:3306/simas_lasalimu_test'],
            ['database' => 'simas_lasalimu_test_test_2', 'url' => ''],
            ['database' => 'simas_lasalimu_test', 'url' => ''],
        ] as $koneksi) {
            $this->assertNull($this->pesanPenjaga($koneksi), json_encode($koneksi));
        }
    }

    public function test_penjagaan_terjadi_sebelum_trait_database(): void
    {
        $this->setKonfigurasiPalsu(['database' => 'simas_lasalimu_dev', 'url' => '']);
        $pengujian = new PenjagaUrutanPengujian('pengujian');
        $pengujian->pasangAplikasi($this->app);
        $dijalankan = false;

        try {
            $pengujian->jalankanSetUpTraits();
        } catch (RuntimeException) {
            $dijalankan = true;
        } finally {
            $this->setKonfigurasiAsli();
        }

        $this->assertTrue($dijalankan, 'Penjaga tidak melempar galat.');
        $this->assertFalse($pengujian->refreshDatabaseDipanggil, 'Trait database berjalan sebelum penjaga.');
    }

    /**
     * Memalsukan koneksi bawaan, menjalankan penjaga, dan mengembalikan
     * pesan galatnya (null bila diterima).
     *
     * @param  array<string, mixed>  $koneksi
     */
    private function pesanPenjaga(array $koneksi): ?string
    {
        $this->setKonfigurasiPalsu($koneksi);
        $pengujian = new PenjagaPengujian('pengujian');
        $pengujian->pasangAplikasi($this->app);

        try {
            $pengujian->jalankanPenjaga();

            return null;
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        } finally {
            $this->setKonfigurasiAsli();
        }
    }

    private ?string $koneksiAsli = null;

    /**
     * @param  array<string, mixed>  $koneksi
     */
    private function setKonfigurasiPalsu(array $koneksi): void
    {
        $this->koneksiAsli = (string) config('database.default');
        config([
            'database.connections.percobaan_penjaga' => [...config('database.connections.'.$this->koneksiAsli), ...$koneksi],
            'database.default' => 'percobaan_penjaga',
        ]);
    }

    private function setKonfigurasiAsli(): void
    {
        config(['database.default' => $this->koneksiAsli]);
        DB::purge('percobaan_penjaga');
    }
}

/**
 * Membuka penjaga TestCase tanpa menjalankan test dengannya.
 */
final class PenjagaPengujian extends TestCase
{
    public function pasangAplikasi(mixed $app): void
    {
        $this->app = $app;
    }

    public function jalankanPenjaga(): void
    {
        $this->pastikanDatabaseUji();
    }
}

/**
 * Mencatat apakah trait RefreshDatabase sempat berjalan di setUpTraits.
 */
final class PenjagaUrutanPengujian extends TestCase
{
    use RefreshDatabase;

    public bool $refreshDatabaseDipanggil = false;

    public function pasangAplikasi(mixed $app): void
    {
        $this->app = $app;
    }

    public function jalankanSetUpTraits(): void
    {
        $this->setUpTraits();
    }

    public function refreshDatabase(): void
    {
        $this->refreshDatabaseDipanggil = true;
    }
}
