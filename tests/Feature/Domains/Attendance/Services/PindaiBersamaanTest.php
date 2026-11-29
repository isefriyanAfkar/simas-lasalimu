<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\HasilScan;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Models\ScanPresensi;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\TestCase;
use Throwable;

/**
 * Two real sessions scanning the same student at once.
 */
class PindaiBersamaanTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }

    private User $perangkat;

    private Siswa $siswa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 07:00:00', 'Asia/Makassar'));
        $this->perangkat = User::factory()->create();
        $this->perangkat->assignRole(Peran::PerangkatPresensi->value);
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        $this->siswa = Siswa::factory()->create();
        PenempatanRombel::factory()->for($this->siswa)->for(Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']))->create();
        KartuPresensi::factory()->create(['kode' => 'BC614E', 'siswa_id' => $this->siswa->id]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        $this->tearDownTerkomit();
    }

    /**
     * While one scan holds the new daily record (not yet committed), a
     * second scan of the same student waits for it (here until its 1 second
     * lock wait timeout, after the retries) instead of writing a second
     * record, and ends as a "scan again" message, not an error.
     */
    public function test_a_second_scan_of_the_same_person_waits_for_the_first(): void
    {
        $kedua = $this->koneksiKedua();
        $hasil = null;

        PresensiHarian::created(function () use ($kedua, &$hasil): void {
            if ($hasil !== null) {
                return;
            }

            $hasil = 'berjalan';
            $semula = DB::getDefaultConnection();
            DB::setDefaultConnection($kedua);

            try {
                $hasil = app(PresensiGerbangService::class)->pindai($this->perangkat, '0012345678')->pesan;
            } catch (Throwable $exception) {
                $hasil = 'galat: '.$exception->getMessage();
            } finally {
                if (DB::connection($kedua)->transactionLevel() > 0) {
                    DB::connection($kedua)->rollBack(0);
                }

                DB::setDefaultConnection($semula);
            }
        });

        app(PresensiGerbangService::class)->pindai($this->perangkat, '0012345678');

        $this->assertSame(PresensiGerbangService::PESAN_BERSAMAAN, $hasil);
        $this->assertSame(1, PresensiHarian::query()->count());
    }

    /**
     * Without gap locks (READ COMMITTED), another session can commit the
     * record between the locking read and the insert. The insert then breaks
     * the unique index, and the scan runs again and is a repeat, not an
     * error. Under REPEATABLE READ (the server default) the other session
     * waits instead, as the test above shows.
     */
    public function test_a_record_committed_meanwhile_by_another_session_makes_the_scan_a_repeat(): void
    {
        $kedua = $this->koneksiKedua();
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $sudah = false;

        PresensiHarian::creating(function (PresensiHarian $rekap) use ($kedua, &$sudah): void {
            if ($sudah) {
                return;
            }

            $sudah = true;
            DB::connection($kedua)->table('presensi_harian')->insert([
                'kelompok' => 'siswa', 'siswa_id' => $rekap->siswa_id, 'tanggal' => $rekap->tanggal->toDateString(),
                'status' => 'hadir', 'jam_masuk' => '06:55:00', 'menit_terlambat' => 0, 'sumber' => 'scan',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        try {
            $hasil = app(PresensiGerbangService::class)->pindai($this->perangkat, '0012345678');
        } finally {
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        $this->assertSame(HasilScan::Ganda, $hasil->hasil);
        $this->assertSame('06:55:00', PresensiHarian::query()->sole()->jam_masuk);
        $this->assertSame([HasilScan::Ganda], ScanPresensi::query()->pluck('hasil')->all());
    }
}
