<?php

namespace Tests\Feature\Deployment;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/**
 * scripts/perbarui.sh menjalankan git pull di tengah jalan. Kalau pull
 * mengubah skrip itu sendiri, skrip harus menjalankan ulang versi barunya
 * (sekali), tanpa down, backup, dan pull kedua. Test ini menjalankan skrip
 * sungguhan lewat bash di folder sementara dengan php, composer, dan dump palsu.
 */
class PerbaruiJalanUlangTest extends TestCase
{
    private string $dasar = '';

    private string $bash = '';

    private string $git = '';

    private string $asal = '';

    private string $kerja = '';

    private string $server = '';

    private string $cadangan = '';

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->bash = $this->cariBash();
        $this->git = (new ExecutableFinder)->find('git') ?? '';

        if ($this->bash === '' || $this->git === '') {
            $this->markTestSkipped('bash atau git tidak tersedia di mesin ini.');
        }

        $this->dasar = $this->garisMiring(sys_get_temp_dir()).'/simas_perbarui_'.bin2hex(random_bytes(6));
        $this->asal = $this->dasar.'/asal.git';
        $this->kerja = $this->dasar.'/kerja';
        $this->server = $this->dasar.'/server';
        $this->cadangan = $this->dasar.'/cadangan';
        $this->log = $this->dasar.'/log.txt';

        mkdir($this->dasar, 0777, true);
        mkdir($this->cadangan, 0777, true);
        file_put_contents($this->log, '');

        $this->siapkanRepositori();
    }

    protected function tearDown(): void
    {
        if ($this->dasar !== '' && is_dir($this->dasar)) {
            $this->hapusFolder($this->dasar);
        }

        parent::tearDown();
    }

    public function test_skrip_baru_dijalankan_ulang_sekali_sesudah_pull(): void
    {
        $this->terbitkanSkripBaru();

        $hasil = $this->jalankanSkrip();
        $keluaran = $hasil->output().$hasil->errorOutput();

        $this->assertContains('artisan penanda-baru', $this->baris(), "Versi baru skrip tidak dipakai sesudah pull.\n".$keluaran);
        $this->assertSame(0, $hasil->exitCode(), $keluaran);
        $this->assertSame(1, substr_count($keluaran, 'menjalankan ulang dengan versi baru'), $keluaran);
        $this->assertSame(1, substr_count($keluaran, '==> Ambil kode terbaru'), $keluaran);
        $this->assertSame(1, substr_count($keluaran, '==> Mode pemeliharaan'), $keluaran);
        $this->assertSame(1, substr_count($keluaran, '==> Backup database'), $keluaran);
        $this->assertSame(1, substr_count($keluaran, '==> Melanjutkan'), $keluaran);
        $this->assertSame(1, count(array_keys($this->baris(), 'artisan down', true)));
        $this->assertSame(1, count(array_keys($this->baris(), 'dump', true)));
        $this->assertSame([
            'artisan down',
            'dump',
            'composer.phar install --no-dev --optimize-autoloader --no-interaction',
            'artisan migrate --force',
            'artisan db:seed --class=PeranDanIzinSeeder --force',
            'artisan db:seed --class=AturanPoinSeeder --force',
            'artisan db:seed --class=KodeSuratSeeder --force',
            'artisan penanda-baru',
            'artisan optimize:clear',
            'artisan optimize',
            'artisan up',
        ], $this->baris());
    }

    public function test_pull_tanpa_perubahan_skrip_tidak_menjalankan_ulang(): void
    {
        file_put_contents($this->kerja.'/catatan.txt', "versi dua\n");
        $this->git(['add', '-A'], $this->kerja);
        $this->git(['commit', '-m', 'Ubah catatan'], $this->kerja);
        $this->git(['push', 'origin', 'HEAD:refs/heads/main'], $this->kerja);

        $hasil = $this->jalankanSkrip();
        $keluaran = $hasil->output().$hasil->errorOutput();

        $this->assertSame(0, $hasil->exitCode(), $keluaran);
        $this->assertStringNotContainsString('menjalankan ulang', $keluaran);
        $this->assertStringNotContainsString('==> Melanjutkan', $keluaran);
        $this->assertSame(1, substr_count($keluaran, '==> Ambil kode terbaru'), $keluaran);
        $this->assertSame('versi dua', trim((string) file_get_contents($this->server.'/catatan.txt')));
        $this->assertSame([
            'artisan down',
            'dump',
            'composer.phar install --no-dev --optimize-autoloader --no-interaction',
            'artisan migrate --force',
            'artisan db:seed --class=PeranDanIzinSeeder --force',
            'artisan db:seed --class=AturanPoinSeeder --force',
            'artisan db:seed --class=KodeSuratSeeder --force',
            'artisan optimize:clear',
            'artisan optimize',
            'artisan up',
        ], $this->baris());
    }

    public function test_mode_lanjutan_yang_gagal_menyebut_backup_lari_pertama(): void
    {
        $this->terbitkanSkripBaru();

        $hasil = $this->jalankanSkrip(['SIMAS_TEST_PHP_GAGAL' => 'migrate']);
        $keluaran = $hasil->output().$hasil->errorOutput();

        $this->assertSame(1, substr_count($keluaran, '==> Melanjutkan'), $keluaran);
        $this->assertSame(1, $hasil->exitCode(), $keluaran);
        $this->assertStringContainsString('GAGAL pada langkah: Migrasi database', $keluaran);
        $this->assertMatchesRegularExpression('/Backup database ada di: .*simas-\d{8}-\d{6}-UTC\.sql\.gz/', $keluaran);
        $this->assertStringNotContainsString('belum dibuat', $keluaran);
        $this->assertStringContainsString('Situs masih dalam mode pemeliharaan.', $keluaran);
        $this->assertCount(1, glob($this->cadangan.'/simas-*.sql.gz'));
        $this->assertSame(1, count(array_keys($this->baris(), 'artisan down', true)));
        $this->assertNotContains('artisan up', $this->baris());
    }

    /**
     * Repositori asal (bare), klon kerja untuk menerbitkan commit, dan klon
     * server tempat skrip dijalankan, berisi artisan, .env, dan skrip palsu.
     */
    private function siapkanRepositori(): void
    {
        $this->git(['init', '--bare', '-b', 'main', $this->asal], $this->dasar);
        $this->git(['init', '-b', 'main', $this->kerja], $this->dasar);
        $this->git(['config', 'core.autocrlf', 'false'], $this->kerja);
        $this->git(['remote', 'add', 'origin', $this->asal], $this->kerja);

        mkdir($this->kerja.'/scripts', 0777, true);
        file_put_contents($this->kerja.'/artisan', "<?php\n");
        file_put_contents($this->kerja.'/catatan.txt', "versi satu\n");
        file_put_contents($this->kerja.'/scripts/perbarui.sh', $this->isiSkripAsli());

        $this->git(['add', '-A'], $this->kerja);
        $this->git(['commit', '-m', 'Awal'], $this->kerja);
        $this->git(['push', 'origin', 'HEAD:refs/heads/main'], $this->kerja);

        $this->git(['-c', 'core.autocrlf=false', 'clone', $this->asal, $this->server], $this->dasar);
        $this->git(['config', 'core.autocrlf', 'false'], $this->server);

        file_put_contents($this->server.'/.env', "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=simas_rekaan\nDB_USERNAME=rekaan\nDB_PASSWORD=rekaan-saja\n");

        $this->tulisSkripPalsu('php.sh', <<<'SH'
#!/usr/bin/env bash
echo "$*" >> "$SIMAS_TEST_LOG"
if [ -n "${SIMAS_TEST_PHP_GAGAL:-}" ]; then
    case "$*" in
        *"$SIMAS_TEST_PHP_GAGAL"*) exit 1 ;;
    esac
fi
exit 0
SH);
        $this->tulisSkripPalsu('dump.sh', <<<'SH'
#!/usr/bin/env bash
echo "dump" >> "$SIMAS_TEST_LOG"
echo "-- Dump completed on 2026-12-13"
SH);
    }

    private function terbitkanSkripBaru(): void
    {
        $lama = $this->isiSkripAsli();
        $baru = str_replace(
            'run "Buang cache lama"',
            'run "Penanda versi baru" "$PHP_BIN" artisan penanda-baru'."\n".'run "Buang cache lama"',
            $lama,
            $jumlah,
        );

        $this->assertSame(1, $jumlah, 'Langkah "Buang cache lama" tidak ditemukan di skrip.');

        file_put_contents($this->kerja.'/scripts/perbarui.sh', $baru);
        $this->git(['add', '-A'], $this->kerja);
        $this->git(['commit', '-m', 'Skrip baru'], $this->kerja);
        $this->git(['push', 'origin', 'HEAD:refs/heads/main'], $this->kerja);
    }

    /**
     * @param  array<string, string>  $tambahan
     */
    private function jalankanSkrip(array $tambahan = []): ProcessResult
    {
        return Process::path($this->server)
            ->timeout(120)
            ->env($tambahan + [
                'PHP_BIN' => $this->dasar.'/php.sh',
                'COMPOSER_PHAR' => 'composer.phar',
                'BACKUP_DIR' => $this->cadangan,
                'DUMP_BIN' => $this->dasar.'/dump.sh',
                'SIMAS_TEST_LOG' => $this->log,
                'SIMAS_PERBARUI_LANJUT' => '',
            ])
            ->run([$this->bash, 'scripts/perbarui.sh']);
    }

    /**
     * @return list<string>
     */
    private function baris(): array
    {
        $isi = trim((string) file_get_contents($this->log));

        return $isi === '' ? [] : array_map('trim', explode("\n", $isi));
    }

    private function isiSkripAsli(): string
    {
        $jalur = getenv('SIMAS_TEST_SKRIP_PERBARUI') ?: base_path('scripts/perbarui.sh');

        return (string) file_get_contents($jalur);
    }

    private function tulisSkripPalsu(string $nama, string $isi): void
    {
        $jalur = $this->dasar.'/'.$nama;
        file_put_contents($jalur, $isi."\n");
        chmod($jalur, 0755);
    }

    /**
     * @param  list<string>  $argumen
     */
    private function git(array $argumen, string $folder): void
    {
        $hasil = Process::path($folder)->timeout(60)->env([
            'GIT_AUTHOR_NAME' => 'Uji',
            'GIT_AUTHOR_EMAIL' => 'uji@example.test',
            'GIT_COMMITTER_NAME' => 'Uji',
            'GIT_COMMITTER_EMAIL' => 'uji@example.test',
        ])->run([$this->git, ...$argumen]);

        $this->assertTrue($hasil->successful(), 'git '.implode(' ', $argumen).': '.$hasil->errorOutput());
    }

    private function cariBash(): string
    {
        $pencari = new ExecutableFinder;

        if (PHP_OS_FAMILY !== 'Windows') {
            return $pencari->find('bash') ?? '';
        }

        $kandidat = [];
        $git = $pencari->find('git');

        if ($git !== null) {
            $kandidat[] = dirname($git, 2).'/bin/bash.exe';
            $kandidat[] = dirname($git, 3).'/bin/bash.exe';
            $kandidat[] = dirname($git, 3).'/usr/bin/bash.exe';
        }

        $kandidat[] = 'C:/Program Files/Git/bin/bash.exe';

        foreach ($kandidat as $jalur) {
            if (is_file($jalur)) {
                return $jalur;
            }
        }

        return '';
    }

    private function garisMiring(string $jalur): string
    {
        return rtrim(str_replace('\\', '/', $jalur), '/');
    }

    private function hapusFolder(string $folder): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            @chmod($item->getPathname(), 0777);
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($folder);
    }
}
