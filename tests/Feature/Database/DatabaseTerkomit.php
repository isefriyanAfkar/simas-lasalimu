<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\LaravelSettings\SettingsContainer;
use Tests\TestCase;

/**
 * Untuk test yang datanya harus ter-commit, supaya koneksi kedua ("kedua",
 * sesi database sendiri) melihatnya dan menunggu kuncinya: test konkurensi.
 * Tabel dikosongkan sebelum dan sesudah setiap test, kecuali tabel yang
 * barisnya berasal dari migration.
 *
 * Tabel settings (spatie/laravel-settings) tidak dikosongkan, tetapi
 * seluruh barisnya dicatat sesudah database dipastikan database test dan
 * dikembalikan persis setelah test selesai: baris yang diubah dikembalikan,
 * yang ditambah dihapus, yang dihapus dimasukkan lagi. Pemulihan berjalan
 * lewat kait trait Laravel (setUpDatabaseTerkomit dan
 * tearDownDatabaseTerkomit, lihat InteractsWithTestCaseLifecycle::setUpTraits),
 * sehingga berlaku untuk setiap test pemakai trait ini tanpa kode tambahan,
 * juga yang punya setUp atau tearDown sendiri, dan dijalankan di koneksi
 * bawaan yang asli walaupun test memindahkan koneksi bawaan.
 *
 * Setiap test yang memakai trait ini atau koneksi kedua berhenti sebelum
 * menulis ke, memigrasi, atau mengosongkan database yang namanya, menurut
 * laporan server yang tersambung, tidak berakhiran _test atau _test_<angka>.
 */
trait DatabaseTerkomit
{
    use DatabaseTruncation;

    public const string KONEKSI_KEDUA = 'kedua';

    /**
     * Nama koneksi bawaan saat test dimulai, tempat tabel settings dicatat
     * dan dikembalikan.
     */
    private ?string $koneksiPengaturanSemula = null;

    /**
     * Seluruh baris tabel settings saat test dimulai.
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $barisPengaturanSemula = null;

    /**
     * Rows the migrations insert, which the other tests rely on.
     *
     * @var list<string>
     */
    protected array $exceptTables = ['kunci_identitas', 'status_kepegawaian', 'settings', 'waktu_presensi'];

    /**
     * Stops the test unless $koneksi is connected to a test database, as
     * the server itself reports it (SELECT DATABASE()): the configuration is
     * not trusted, DB_URL wins over DB_DATABASE. Only that read runs before
     * the check; nothing is written.
     */
    public static function pastikanDatabaseTest(string $koneksi): void
    {
        $nama = (string) (DB::connection($koneksi)->selectOne('select database() as nama')->nama ?? '');

        if (! self::namaDatabaseTest($nama)) {
            throw new RuntimeException("Test ini meng-commit dan mengosongkan tabel, jadi hanya boleh berjalan di database yang namanya berakhiran _test atau _test_<angka>. Koneksi {$koneksi} tersambung ke database \"{$nama}\". Periksa DB_DATABASE dan DB_URL di phpunit.xml.");
        }
    }

    /**
     * Ends in _test, or in _test_<number> (php artisan test --parallel),
     * with a non-empty prefix: the rule lives in TestCase::namaDatabaseUji.
     */
    public static function namaDatabaseTest(string $nama): bool
    {
        return TestCase::namaDatabaseUji($nama);
    }

    protected function beforeTruncatingDatabase(): void
    {
        self::pastikanDatabaseTest((string) config('database.default'));
    }

    /**
     * Kait setUp trait: dipanggil Laravel sesudah truncateDatabaseTables
     * (yang lebih dulu memanggil beforeTruncatingDatabase, jadi database
     * sudah dipastikan database test) dan sebelum setUp test. Mencatat
     * seluruh baris tabel settings.
     */
    protected function setUpDatabaseTerkomit(): void
    {
        $this->koneksiPengaturanSemula = (string) config('database.default');
        $this->barisPengaturanSemula = DB::connection($this->koneksiPengaturanSemula)
            ->table('settings')
            ->orderBy('id')
            ->get()
            ->map(fn (object $baris): array => (array) $baris)
            ->all();
    }

    /**
     * Kait tearDown trait: dijalankan Laravel sesudah tearDown test dan
     * sebelum aplikasi dibuang. Mengembalikan isi tabel settings persis
     * seperti yang dicatat, di koneksi bawaan yang asli, lalu melupakan
     * instance settings di container supaya tidak ada nilai basi.
     */
    protected function tearDownDatabaseTerkomit(): void
    {
        if ($this->barisPengaturanSemula === null || $this->koneksiPengaturanSemula === null) {
            return;
        }

        $koneksi = DB::connection($this->koneksiPengaturanSemula);
        $koneksi->rollBack(0);
        $baris = $this->barisPengaturanSemula;
        $koneksi->transaction(function () use ($koneksi, $baris): void {
            $koneksi->table('settings')->delete();

            if ($baris !== []) {
                $koneksi->table('settings')->insert($baris);
            }
        });

        foreach ($this->app->make(SettingsContainer::class)->getSettingClasses() as $kelas) {
            $this->app->forgetInstance($kelas);
        }

        $this->barisPengaturanSemula = null;
    }

    protected function tearDown(): void
    {
        if (isset($this->app)) {
            DB::connection()->rollBack(0);
            $this->truncateTablesForAllConnections();
        }

        parent::tearDown();
    }

    /**
     * A second connection to the same test database, waiting at most
     * $tungguDetik seconds for a lock.
     */
    protected function koneksiKedua(int $tungguDetik = 1): string
    {
        config(['database.connections.'.self::KONEKSI_KEDUA => config('database.connections.'.config('database.default'))]);
        self::pastikanDatabaseTest(self::KONEKSI_KEDUA);
        DB::connection(self::KONEKSI_KEDUA)->statement("SET SESSION innodb_lock_wait_timeout = {$tungguDetik}");

        return self::KONEKSI_KEDUA;
    }
}
