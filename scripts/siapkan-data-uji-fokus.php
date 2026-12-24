<?php

/**
 * Menyiapkan data di DATABASE TEST untuk scripts/uji-fokus-halaman-asli.ps1:
 * peran dan izin, tahun ajaran aktif, satu rombel, satu petugas perpustakaan
 * (tendik, kata sandi "password"), dan dua belas siswa berkartu.
 *
 * Hanya alat bantu uji di laptop pengembang; tidak dipakai aplikasi. Menolak
 * berjalan bila database bukan simas_lasalimu_test. Data ini hilang sendiri
 * pada lari test berikutnya (migrate:fresh milik RefreshDatabase).
 *
 * Pemakaian: php scripts/siapkan-data-uji-fokus.php <berkas keluaran .json>
 * Keluaran JSON: username, password, siswa [{nama, kode}].
 */

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

if ($argc < 2) {
    fwrite(STDERR, "Pemakaian: php scripts/siapkan-data-uji-fokus.php <berkas keluaran .json>\n");
    exit(2);
}

const DATABASE_UJI = 'simas_lasalimu_test';

putenv('APP_ENV=testing');
putenv('DB_DATABASE='.DATABASE_UJI);
putenv('DB_URL=');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = DATABASE_UJI;
$_ENV['DB_URL'] = $_SERVER['DB_URL'] = '';

require __DIR__.'/../vendor/autoload.php';

$aplikasi = require __DIR__.'/../bootstrap/app.php';
$aplikasi->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== DATABASE_UJI) {
    fwrite(STDERR, 'Ditolak: database bukan '.DATABASE_UJI.' (terbaca '.DB::connection()->getDatabaseName().").\n");
    exit(1);
}

(new PeranDanIzinSeeder)->run();

$namaTahunAjaran = now()->year.'/'.(now()->year + 1);
$tahunAjaran = TahunAjaran::query()->where('nama', $namaTahunAjaran)->first();

if ($tahunAjaran === null) {
    $tahunAjaranService = app(TahunAjaranService::class);
    $tahunAjaran = $tahunAjaranService->create([
        'nama' => $namaTahunAjaran,
        'tanggal_mulai' => now()->subDays(60)->toDateString(),
        'tanggal_selesai' => now()->addDays(120)->toDateString(),
    ]);
    $tahunAjaranService->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
}

$rombel = Rombel::query()->where('tahun_ajaran_id', $tahunAjaran->getKey())->first()
    ?? Rombel::factory()->create(['tahun_ajaran_id' => $tahunAjaran->getKey()]);

/**
 * Mengulang pembuatan data acak bila Faker kebetulan menabrak indeks unik
 * (database test menampung data lari-lari sebelumnya).
 *
 * @template T
 *
 * @param  callable(): T  $buat
 * @return T
 */
function ulangiBilaTabrakan(callable $buat): mixed
{
    for ($percobaan = 1; ; $percobaan++) {
        try {
            return $buat();
        } catch (UniqueConstraintViolationException $galat) {
            if ($percobaan >= 8) {
                throw $galat;
            }
        }
    }
}

$penanda = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
$namaPengguna = 'petugasfokus'.random_int(1000, 9999);
$petugas = ulangiBilaTabrakan(fn () => Ptk::factory()->tendik()->create());
$petugas->user->update(['username' => $namaPengguna]);

$pengaturan = app(PengaturanPerpustakaan::class);
$pengaturan->petugas_ptk_ids = [(int) $petugas->getKey()];
$pengaturan->save();

$daftar = [];

foreach (range(1, 12) as $urutan) {
    $nama = 'Siswa '.$penanda.' '.str_pad((string) $urutan, 2, '0', STR_PAD_LEFT);
    $siswa = ulangiBilaTabrakan(fn () => Siswa::factory()->create());
    $siswa->user->update(['name' => $nama]);
    $siswa->penempatanRombel()->create(['rombel_id' => $rombel->getKey(), 'tahun_ajaran_id' => $tahunAjaran->getKey()]);
    $kode = ulangiBilaTabrakan(fn () => KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey(), 'kode' => '7'.str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT).str_pad((string) $urutan, 2, '0', STR_PAD_LEFT)]))->kode;
    $daftar[] = ['nama' => $nama, 'kode' => $kode];
}

file_put_contents($argv[1], json_encode(['username' => $namaPengguna, 'password' => 'password', 'siswa' => $daftar], JSON_PRETTY_PRINT));
