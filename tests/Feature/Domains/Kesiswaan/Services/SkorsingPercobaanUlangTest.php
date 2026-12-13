<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Attendance\Events\PresensiDihapus;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Events\SkorsingBerubah;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDOException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * SkorsingService::catat dan ::batal berjalan dengan DB::transaction(...,
 * attempts: 3): transaksi yang digagalkan deadlock (1213), lock wait timeout
 * (1205), atau 1020 dijalankan ulang sampai tiga kali. Tanpa transaksi luar
 * (DatabaseTerkomit, bukan RefreshDatabase): Laravel hanya mengulang transaksi
 * paling luar. Deadlock dipaksa dengan melempar QueryException berkode 1213
 * tepat sebelum log skorsing ditulis (langkah terakhir; skorsing, perubahan
 * presensi, dan event presensi sudah terjadi di dalam transaksi itu) pada
 * percobaan pertama saja.
 *
 * Yang dibuktikan: hasil akhirnya sama seperti tanpa gangguan, tanpa efek
 * ganda: satu skorsing, satu log, satu kali tiap event (event
 * ShouldDispatchAfterCommit milik percobaan yang gagal dibuang).
 *
 * Jadwal contoh JadwalMengajarContoh, Senin 7 Desember 2026 (D) ditutup pada
 * Selasa 8 Desember 08.00: Andi belum punya catatan pada D, jadi dibuatkan
 * alpa. BK adalah Sari.
 */
class SkorsingPercobaanUlangTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }
    use JadwalMengajarContoh;

    private int $dihapus = 0;

    private int $tercatat = 0;

    private int $skorsingBerubah = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => LayananMapel::Bk->value]);
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-07';
        $pengaturan->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));
        app(PenutupanPresensiService::class)->jalankan();
        $this->assertSame('alpa', PresensiHarian::query()->where('siswa_id', $this->andi->id)->where('tanggal', '2026-12-07')->sole()->status->value);
        Event::listen(PresensiDihapus::class, function (): void {
            $this->dihapus++;
        });
        Event::listen(PresensiTercatat::class, function (): void {
            $this->tercatat++;
        });
        Event::listen(SkorsingBerubah::class, function (): void {
            $this->skorsingBerubah++;
        });
    }

    protected function tearDown(): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = null;
        $pengaturan->save();

        $this->tearDownTerkomit();
    }

    public function test_catat_diulang_sesudah_deadlock_dan_tanpa_efek_ganda(): void
    {
        $this->gagalkanLogSkorsing('skorsing_dicatat', 1);

        $skorsing = $this->service()->catat($this->sari->user, ['siswa_id' => $this->andi->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);

        $this->assertTrue(SkorsingSiswa::query()->sole()->is($skorsing));
        $this->assertSame(1, Activity::query()->where('event', 'skorsing_dicatat')->count());
        $this->assertSame(1, Activity::query()->where('event', 'alpa_otomatis_dihapus')->count());
        $this->assertNull(PresensiHarian::query()->where('siswa_id', $this->andi->id)->where('tanggal', '2026-12-07')->first());
        $this->assertSame(3, PenutupanPresensi::query()->where('kelompok', 'siswa')->where('tanggal', '2026-12-07')->sole()->jumlah_alpa);
        $this->assertSame(1, $this->skorsingBerubah);
        $this->assertSame(1, $this->dihapus);
    }

    public function test_batal_diulang_sesudah_deadlock_dan_tanpa_efek_ganda(): void
    {
        $skorsing = $this->service()->catat($this->sari->user, ['siswa_id' => $this->andi->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);
        $this->dihapus = $this->tercatat = $this->skorsingBerubah = 0;
        $this->gagalkanLogSkorsing('skorsing_dibatalkan', 1);

        $this->service()->batal($this->sari->user, $skorsing, 'Salah catat');

        $terkini = SkorsingSiswa::query()->sole();
        $this->assertTrue($terkini->dibatalkan());
        $this->assertSame('Salah catat', $terkini->alasan_batal);
        $this->assertSame(1, Activity::query()->where('event', 'skorsing_dibatalkan')->count());
        $this->assertSame(1, Activity::query()->where('event', 'alpa_otomatis_dipulihkan')->count());
        $this->assertSame(1, PresensiHarian::query()->where('siswa_id', $this->andi->id)->where('tanggal', '2026-12-07')->count());
        $this->assertSame(4, PenutupanPresensi::query()->where('kelompok', 'siswa')->where('tanggal', '2026-12-07')->sole()->jumlah_alpa);
        $this->assertSame(1, $this->skorsingBerubah);
        $this->assertSame(1, $this->tercatat);
    }

    public function test_catat_yang_gagal_tiga_kali_tidak_meninggalkan_apa_pun(): void
    {
        $percobaan = $this->gagalkanLogSkorsing('skorsing_dicatat', 3);

        try {
            $this->service()->catat($this->sari->user, ['siswa_id' => $this->andi->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);
            $this->fail('Skorsing tersimpan padahal semua percobaan digagalkan.');
        } catch (QueryException $galat) {
            $this->assertSame(1213, $galat->errorInfo[1] ?? null);
        }

        $this->assertSame(3, $percobaan());
        $this->assertSame(0, SkorsingSiswa::query()->count());
        $this->assertSame(0, Activity::query()->where('event', 'skorsing_dicatat')->count());
        $this->assertSame(0, Activity::query()->where('event', 'alpa_otomatis_dihapus')->count());
        $this->assertSame('alpa', PresensiHarian::query()->where('siswa_id', $this->andi->id)->where('tanggal', '2026-12-07')->sole()->status->value);
        $this->assertSame(4, PenutupanPresensi::query()->where('kelompok', 'siswa')->where('tanggal', '2026-12-07')->sole()->jumlah_alpa);
        $this->assertSame([0, 0], [$this->skorsingBerubah, $this->dihapus]);
    }

    /**
     * Melempar deadlock (1213) tepat sebelum log berevent $event ditulis,
     * pada $kali percobaan pertama.
     *
     * @return callable(): int jumlah deadlock yang dilempar
     */
    private function gagalkanLogSkorsing(string $event, int $kali): callable
    {
        $dilempar = 0;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$dilempar, $event, $kali): void {
            if ($dilempar >= $kali || ! str_contains($sql, 'insert into `activity_log`') || ! in_array($event, $bindings, true)) {
                return;
            }

            $dilempar++;
            $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

            throw new QueryException(DB::getDefaultConnection(), $sql, $bindings, $pdo);
        });

        return function () use (&$dilempar): int {
            return $dilempar;
        };
    }

    private function service(): SkorsingService
    {
        return app(SkorsingService::class);
    }
}
