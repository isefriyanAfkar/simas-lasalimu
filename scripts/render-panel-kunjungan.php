<?php

/**
 * Merender panel halaman Kunjungan perpustakaan (view yang SAMA dengan yang
 * dipakai halaman /guru/kunjungan) menjadi HTML mandiri, dipakai
 * scripts/uji-fokus-kunjungan.ps1 untuk menguji fokus kolom kartu di Edge.
 *
 * Hanya alat bantu uji di laptop pengembang; tidak dipakai aplikasi. Aplikasi
 * dijalankan dengan database test (bukan dev), dan view ini tidak membaca
 * database sama sekali. Data tampilan (tujuan, hasil, cari) diberikan lewat
 * argumen JSON.
 *
 * Pemakaian: php scripts/render-panel-kunjungan.php <berkas keluaran .html> [json data]
 */

use App\Domains\Perpustakaan\Enums\TujuanKunjungan;
use Illuminate\Contracts\Console\Kernel;

if ($argc < 2) {
    fwrite(STDERR, "Pemakaian: php scripts/render-panel-kunjungan.php <berkas keluaran .html> [json data]\n");
    exit(2);
}

putenv('APP_ENV=testing');
putenv('DB_DATABASE=simas_lasalimu_test');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = 'simas_lasalimu_test';

require __DIR__.'/../vendor/autoload.php';

$aplikasi = require __DIR__.'/../bootstrap/app.php';
$aplikasi->make(Kernel::class)->bootstrap();

$namaDatabase = (string) $aplikasi['db']->connection()->getDatabaseName();

if ($namaDatabase !== 'simas_lasalimu_test') {
    fwrite(STDERR, "Ditolak: database yang terhubung adalah \"{$namaDatabase}\", bukan simas_lasalimu_test.\n");
    exit(3);
}

$data = array_merge([
    'pilihanTujuan' => TujuanKunjungan::pilihan(),
    'tujuan' => TujuanKunjungan::MembacaBuku->value,
    'hasil' => null,
    'cari' => '',
    'hasilCari' => [],
], json_decode($argv[2] ?? '{}', true) ?: []);

$html = view('filament.guru.pages.perpustakaan.kunjungan-panel', $data)->render();

file_put_contents($argv[1], $html);
