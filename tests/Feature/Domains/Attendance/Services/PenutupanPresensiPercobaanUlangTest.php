<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Foundation\Services\KesehatanServer;
use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PDOException;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\TestCase;
use Throwable;

/**
 * PenutupanPresensiService::tutup berjalan dengan DB::transaction(...,
 * attempts: 3) per pasangan (tanggal, kelompok), dan jalankan() menangkap
 * galat per pasangan dengan Log::error supaya pasangan lain dan hari
 * sesudahnya tetap ditutup. Tanpa transaksi luar (DatabaseTerkomit):
 * Laravel hanya mengulang transaksi paling luar.
 *
 * Galat dipaksa lewat kait koneksi (beforeExecuting) milik test, tanpa kait
 * di kode produksi: deadlock (1213) dilempar tepat sebelum query tertentu
 * dijalankan. 2026-12-01 (D) hari Selasa, 2026-12-02 (D+1) hari Rabu; kedua
 * hari sudah lewat batas pulang pada Rabu 17.01 WITA.
 */
class PenutupanPresensiPercobaanUlangTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }

    private Rombel $xa;

    private Siswa $budi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = Siswa::factory()->create();
        PenempatanRombel::factory()->for($this->budi)->for($this->xa)->create();
        Ptk::factory()->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        $this->tearDownTerkomit();
    }

    public function test_pasangan_yang_terus_gagal_tidak_menghentikan_pasangan_lain_dan_hari_sesudahnya(): void
    {
        Log::spy();
        $gagal = true;
        $dilempar = $this->gagalkanInsertAlpa('2026-12-01', 'siswa', 3, $gagal);

        $galat = null;
        $hasil = [];

        try {
            $hasil = $this->jalankan('2026-12-02 17:01:00');
        } catch (Throwable $e) {
            $galat = $e;
        }

        $this->assertNull($galat, 'jalankan() tidak boleh melempar galat satu pasangan.');
        $this->assertSame(3, $dilempar(), 'Transaksi pasangan yang gagal dicoba tiga kali.');
        $this->assertSame(['2026-12-01 ptk', '2026-12-02 ptk', '2026-12-02 siswa'], $this->kunci($hasil));
        $this->assertSame(3, PenutupanPresensi::query()->count());
        $this->assertFalse(PenutupanPresensi::query()->where('tanggal', '2026-12-01')->where('kelompok', 'siswa')->exists());
        $this->assertSame(0, PresensiHarian::query()->where('tanggal', '2026-12-01')->whereNotNull('siswa_id')->count());
        $this->assertSame(1, PresensiHarian::query()->where('tanggal', '2026-12-01')->whereNotNull('ptk_id')->count());
        $this->assertSame(1, PresensiHarian::query()->where('tanggal', '2026-12-02')->whereNotNull('ptk_id')->count());
        $this->assertSame([$this->budi->id], PresensiHarian::query()->where('tanggal', '2026-12-02')->whereNotNull('siswa_id')->pluck('siswa_id')->all());
        Log::shouldHaveReceived('error')->once();

        $gagal = false;
        $berikutnya = $this->jalankan('2026-12-02 17:30:00');

        $this->assertSame(['2026-12-01 siswa'], $this->kunci($berikutnya));
        $this->assertSame(4, PenutupanPresensi::query()->count());
        $this->assertSame(StatusPresensi::Alpa, PresensiHarian::query()->where('tanggal', '2026-12-01')->where('siswa_id', $this->budi->id)->sole()->status);
        $this->assertSame(1, PenutupanPresensi::query()->where('tanggal', '2026-12-01')->where('kelompok', 'siswa')->sole()->jumlah_alpa);
    }

    public function test_pasangan_yang_terus_gagal_tercatat_untuk_kesehatan_server_dan_penutupan_gerbang_terakhir_tidak_diperbarui(): void
    {
        Log::spy();
        $gagal = true;
        $this->gagalkanInsertAlpa('2026-12-01', 'siswa', 3, $gagal);

        $this->jalankan('2026-12-02 17:01:00');

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $pesan, array $konteks): bool => $pesan === 'Penutupan presensi 2026-12-01 siswa gagal.');
        $this->app->forgetInstance(CatatanKesehatan::class);
        $catatan = app(CatatanKesehatan::class);
        $this->assertSame('gerbang', $catatan->penutupan_gagal_jenis);
        $this->assertSame(CarbonImmutable::parse('2026-12-02 17:01:00', 'Asia/Makassar')->getTimestamp(), $catatan->penutupan_gagal_pada);
        $this->assertStringStartsWith('QueryException: ', (string) $catatan->penutupan_gagal_pesan);
        $this->assertNull($catatan->penutupan_gerbang_terakhir);
        $this->assertSame('gerbang', app(KesehatanServer::class)->penutupanGagalTerbuka()['jenis'] ?? null);

        $gagal = false;
        $this->jalankan('2026-12-02 17:30:00');

        $this->app->forgetInstance(CatatanKesehatan::class);
        $this->assertSame(CarbonImmutable::parse('2026-12-02 17:30:00', 'Asia/Makassar')->getTimestamp(), app(CatatanKesehatan::class)->penutupan_gerbang_terakhir);
        $this->assertNull(app(KesehatanServer::class)->penutupanGagalTerbuka());
    }

    public function test_jalan_tanpa_galat_mencatat_penutupan_gerbang_terakhir_dan_tanpa_kegagalan(): void
    {
        $this->jalankan('2026-12-01 17:01:00');

        $this->app->forgetInstance(CatatanKesehatan::class);
        $catatan = app(CatatanKesehatan::class);
        $this->assertSame(CarbonImmutable::parse('2026-12-01 17:01:00', 'Asia/Makassar')->getTimestamp(), $catatan->penutupan_gerbang_terakhir);
        $this->assertNull($catatan->penutupan_gagal_pada);
    }

    public function test_transaksi_yang_gagal_sekali_karena_deadlock_diulang_tanpa_log_galat_dan_tanpa_event_ganda(): void
    {
        Log::spy();
        $hadir = Siswa::factory()->create();
        PenempatanRombel::factory()->for($hadir)->for($this->xa)->create();
        PresensiHarian::factory()->create(['siswa_id' => $hadir->id, 'tanggal' => '2026-12-01']);
        $tercatat = 0;
        Event::listen(PresensiTercatat::class, function () use (&$tercatat): void {
            $tercatat++;
        });
        $dilempar = $this->gagalkanCatatanTanpaPulang(1);

        $galat = null;
        $hasil = [];

        try {
            $hasil = $this->jalankan('2026-12-01 17:01:00');
        } catch (Throwable $e) {
            $galat = $e;
        }

        $this->assertNull($galat, 'Deadlock sekali harus diulang, bukan dilempar.');
        $this->assertSame(1, $dilempar());
        $this->assertSame(['2026-12-01 ptk', '2026-12-01 siswa'], $this->kunci($hasil));
        $this->assertSame(1, PenutupanPresensi::query()->where('tanggal', '2026-12-01')->where('kelompok', 'siswa')->count());
        $this->assertSame(1, PenutupanPresensi::query()->where('tanggal', '2026-12-01')->where('kelompok', 'siswa')->sole()->jumlah_alpa);
        $this->assertSame(1, PenutupanPresensi::query()->where('tanggal', '2026-12-01')->where('kelompok', 'siswa')->sole()->jumlah_tanpa_pulang);
        $this->assertSame(1, PresensiHarian::query()->where('tanggal', '2026-12-01')->where('siswa_id', $this->budi->id)->count());
        $this->assertSame(2, $tercatat, 'Satu kali per alpa (siswa dan PTK), tanpa event dari percobaan yang gagal.');
        Log::shouldNotHaveReceived('error');
    }

    /**
     * @return list<array{tanggal: string, kelompok: string, hari_sekolah: bool, alpa: int, tanpa_pulang: int}>
     */
    private function jalankan(string $waktu): array
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($waktu, 'Asia/Makassar'));

        return app(PenutupanPresensiService::class)->jalankan();
    }

    /**
     * @param  list<array{tanggal: string, kelompok: string, hari_sekolah: bool, alpa: int, tanpa_pulang: int}>  $hasil
     * @return list<string>
     */
    private function kunci(array $hasil): array
    {
        $kunci = array_map(fn (array $baris): string => "{$baris['tanggal']} {$baris['kelompok']}", $hasil);
        sort($kunci);

        return $kunci;
    }

    /**
     * Melempar deadlock (1213) tepat sebelum alpa $kelompok pada $tanggal
     * dimasukkan, setiap kali selama $gagal true, paling banyak $batas kali.
     *
     * @return callable(): int jumlah deadlock yang dilempar
     */
    private function gagalkanInsertAlpa(string $tanggal, string $kelompok, int $batas, bool &$gagal): callable
    {
        $dilempar = 0;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$dilempar, &$gagal, $tanggal, $kelompok, $batas): void {
            if (! $gagal || $dilempar >= $batas || ! str_contains($sql, 'into `presensi_harian`') || ! in_array($tanggal, $bindings, true) || ! in_array($kelompok, $bindings, true)) {
                return;
            }

            $dilempar++;

            throw $this->deadlock($sql, $bindings);
        });

        return function () use (&$dilempar): int {
            return $dilempar;
        };
    }

    /**
     * Melempar deadlock (1213) tepat sebelum catatan "tidak scan pulang"
     * ditulis (sesudah alpa dimasukkan dan event alpa diantrekan), pada $kali
     * percobaan pertama.
     *
     * @return callable(): int jumlah deadlock yang dilempar
     */
    private function gagalkanCatatanTanpaPulang(int $kali): callable
    {
        $dilempar = 0;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$dilempar, $kali): void {
            if ($dilempar >= $kali || ! str_starts_with($sql, 'update `presensi_harian` set `keterangan`')) {
                return;
            }

            $dilempar++;

            throw $this->deadlock($sql, $bindings);
        });

        return function () use (&$dilempar): int {
            return $dilempar;
        };
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    private function deadlock(string $sql, array $bindings): QueryException
    {
        $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

        return new QueryException(DB::getDefaultConnection(), $sql, $bindings, $pdo);
    }
}
