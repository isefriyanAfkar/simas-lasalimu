<?php

/**
 * Proses anak untuk test dua sesi database sungguhan yang harus berjalan
 * BERSAMAAN (satu proses PHP tidak bisa menjalankan dua transaksi yang
 * saling menunggu). Bukan test dan tidak dimuat PHPUnit; dijalankan
 * test lewat proc_open: php AnakProses.php <aksi>, dengan parameter JSON di
 * variabel lingkungan ANAK_PARAMETER.
 *
 * Aksi: skorsing_catat (user_id, siswa_id, mulai, selesai), skorsing_batal
 * (user_id, skorsing_id, alasan), presensi_manual (user_id, data).
 * Parameter umum: sekarang (waktu uji, zona Asia/Jakarta),
 * sinyal_setelah (daftar potongan SQL; sekali, sesudah kueri berpotongan itu
 * selesai), sinyal_sebelum (potongan SQL; sekali, tepat sebelum kueri itu
 * dijalankan), dan tahan (true: sesudah sinyal_setelah, berhenti membaca
 * satu baris dari STDIN, supaya test pemanggil mengatur urutan).
 *
 * Keluaran: baris "SIAP" saat sinyal, lalu satu baris "HASIL {json}".
 * Proses menolak berjalan di database yang namanya bukan *_test.
 */

use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Services\SkorsingService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Database\DatabaseTerkomit;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

DatabaseTerkomit::pastikanDatabaseTest((string) config('database.default'));
DB::statement('SET SESSION innodb_lock_wait_timeout = 10');

$aksi = (string) ($argv[1] ?? '');
$parameter = json_decode((string) getenv('ANAK_PARAMETER'), true, 512, JSON_THROW_ON_ERROR);

if (isset($parameter['sekarang'])) {
    $sekarang = CarbonImmutable::parse((string) $parameter['sekarang'], 'Asia/Jakarta');
    Carbon::setTestNow($sekarang);
    CarbonImmutable::setTestNow($sekarang);
}

$sinyal = function (): void {
    fwrite(STDOUT, "SIAP\n");
    fflush(STDOUT);
};

$mulai = 0;
$gulung = 0;
Event::listen(TransactionBeginning::class, function () use (&$mulai): void {
    $mulai++;
});
Event::listen(TransactionRolledBack::class, function () use (&$gulung): void {
    $gulung++;
});

$sudahSetelah = false;
$setelah = array_map('strtolower', (array) ($parameter['sinyal_setelah'] ?? []));

if ($setelah !== []) {
    DB::listen(function ($kueri) use (&$sudahSetelah, $setelah, $parameter, $sinyal): void {
        $sql = strtolower($kueri->sql);

        if ($sudahSetelah) {
            return;
        }

        foreach ($setelah as $potongan) {
            if (! str_contains($sql, $potongan)) {
                return;
            }
        }

        $sudahSetelah = true;
        $sinyal();

        if (($parameter['tahan'] ?? false) === true) {
            fgets(STDIN);
        }
    });
}

$sudahSebelum = false;
$sebelum = strtolower((string) ($parameter['sinyal_sebelum'] ?? ''));

if ($sebelum !== '') {
    DB::connection()->beforeExecuting(function (string $sql) use (&$sudahSebelum, $sebelum, $sinyal): void {
        if (! $sudahSebelum && str_contains(strtolower($sql), $sebelum)) {
            $sudahSebelum = true;
            $sinyal();
        }
    });
}

$hasil = ['ok' => true];

try {
    $pelaku = User::query()->findOrFail($parameter['user_id']);

    if ($aksi === 'skorsing_catat') {
        $skorsing = app(SkorsingService::class)->catat($pelaku, [
            'siswa_id' => $parameter['siswa_id'],
            'tanggal_mulai' => $parameter['mulai'],
            'tanggal_selesai' => $parameter['selesai'],
        ]);
        $hasil['id'] = $skorsing->getKey();
    } elseif ($aksi === 'skorsing_batal') {
        app(SkorsingService::class)->batal($pelaku, (int) $parameter['skorsing_id'], (string) $parameter['alasan']);
    } elseif ($aksi === 'presensi_manual') {
        $rekap = app(PresensiGerbangService::class)->catatManual($pelaku, $parameter['data']);
        $hasil['id'] = $rekap->getKey();
    } else {
        throw new InvalidArgumentException("Aksi tidak dikenal: {$aksi}");
    }
} catch (Throwable $galat) {
    $hasil = [
        'ok' => false,
        'kelas' => $galat::class,
        'pesan' => $galat->getMessage(),
        'kode_database' => $galat instanceof QueryException ? ($galat->errorInfo[1] ?? null) : null,
        'validasi' => $galat instanceof ValidationException ? $galat->errors() : null,
    ];
}

$hasil['transaksi_dimulai'] = $mulai;
$hasil['rollback'] = $gulung;

fwrite(STDOUT, 'HASIL '.json_encode($hasil, JSON_UNESCAPED_UNICODE)."\n");
fflush(STDOUT);
