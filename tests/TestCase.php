<?php

namespace Tests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Berakhiran _test atau _test_<angka> (php artisan test --parallel
     * menambah _test_<token> ke nama dasar, jadi bisa _test_test_<angka>),
     * dengan awalan tidak kosong.
     */
    public static function namaDatabaseUji(string $nama): bool
    {
        return preg_match('/^.+_test(?:_[0-9]+)?$/D', $nama) === 1;
    }

    /**
     * Menghentikan test bila $nama bukan nama database uji. Dipanggil
     * sebelum trait database menulis apa pun.
     */
    public static function pastikanNamaDatabaseUji(string $nama, string $koneksi): void
    {
        if (! self::namaDatabaseUji($nama)) {
            throw new RuntimeException("Test ini hanya boleh berjalan di database yang namanya berakhiran _test atau _test_<angka>, tetapi koneksi {$koneksi} memakai database \"{$nama}\". Perbaiki DB_DATABASE dan DB_URL di phpunit.xml (beri force=\"true\"), lalu jalankan lagi.");
        }
    }

    /**
     * Nama database koneksi bawaan menurut konfigurasi (bukan server): url
     * koneksi didahulukan atas kolom database, seperti yang dilakukan
     * Laravel. Tidak membuka koneksi.
     */
    protected function namaDatabaseKonfigurasi(): string
    {
        $koneksi = (string) config('database.default');
        $url = config("database.connections.{$koneksi}.url");

        if (is_string($url) && $url !== '') {
            $jalur = parse_url($url, PHP_URL_PATH);

            return is_string($jalur) ? rawurldecode(ltrim($jalur, '/')) : '';
        }

        return (string) config("database.connections.{$koneksi}.database");
    }

    /**
     * Penjaga database uji, dijalankan sebelum trait database.
     */
    protected function pastikanDatabaseUji(): void
    {
        self::pastikanNamaDatabaseUji($this->namaDatabaseKonfigurasi(), (string) config('database.default'));
    }

    /**
     * Berjalan sesudah aplikasi dibuat dan sesudah penggantian nama database
     * paratest, tetapi sebelum trait database (RefreshDatabase,
     * DatabaseMigrations, DatabaseTruncation, DatabaseTransactions,
     * DatabaseTerkomit) memigrasi atau menulis apa pun: lihat
     * InteractsWithTestCaseLifecycle::setUpTheTestEnvironment.
     */
    protected function setUpTraits()
    {
        $this->pastikanDatabaseUji();

        return parent::setUpTraits();
    }

    /**
     * Menjalankan $langkah pada $jamSekolah menurut zona waktu sekolah WITA,
     * sementara zona waktu bawaan PHP UTC. Pada pukul 00.00–07.59 WITA,
     * today() PHP masih tanggal kemarin; kode yang membaca hari ini lewat
     * WaktuSekolah tetap mendapat tanggal sekolah.
     *
     * @template T
     *
     * @param  Closure(): T  $langkah
     * @return T
     */
    protected function diJamSekolahWita(string $jamSekolah, Closure $langkah): mixed
    {
        config(['app.timezone' => 'Asia/Makassar']);
        $this->travelTo(CarbonImmutable::parse($jamSekolah, 'Asia/Makassar'));
        $zonaAsal = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            return $langkah();
        } finally {
            date_default_timezone_set($zonaAsal);
        }
    }
}
