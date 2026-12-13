<?php

namespace Tests\Feature\Domains\Attendance\Events;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Events\PresensiDihapus;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\HariLiburService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

/**
 * PresensiDihapus: dipancarkan oleh penghapusan alpa otomatis (hari
 * tertutup yang menjadi libur), hanya untuk baris siswa, dan baru sesudah
 * commit. 2026-12-01 adalah Selasa; presensi dihitung sejak 2026-12-01.
 */
class PresensiDihapusTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Rombel $xa;

    private Siswa $budi;

    /**
     * @var list<array{string, list<int>}>
     */
    private array $kejadian = [];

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
        $this->budi = $this->siswa('Budi');
        Ptk::factory()->create();
        $this->actingAs(User::factory()->operator()->create());
        Event::listen(PresensiDihapus::class, function (PresensiDihapus $event): void {
            $this->kejadian[] = [$event->tanggal, $event->siswaId];
        });
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_libur_siswa_di_hari_tertutup_memancarkan_satu_event_per_hari_untuk_siswa_yang_alpanya_dihapus(): void
    {
        $ani = $this->siswa('Ani');
        $this->tutup('2026-12-03 18:00:00');
        $this->assertSame([], $this->kejadian);

        app(HariLiburService::class)->tambah(['nama' => 'Libur Mendadak', 'tanggal_mulai' => '2026-12-02', 'tanggal_selesai' => '2026-12-03', 'kelompok' => 'siswa']);

        $id = [$this->budi->id, $ani->id];
        sort($id);
        $this->assertSame([['2026-12-02', $id], ['2026-12-03', $id]], $this->kejadian);
    }

    public function test_libur_ptk_menghapus_alpa_ptk_tanpa_memancarkan_event(): void
    {
        $this->tutup('2026-12-02 18:00:00');
        $this->assertSame(2, PresensiHarian::query()->where('kelompok', 'ptk')->count());

        app(HariLiburService::class)->tambah(['nama' => 'Libur PTK', 'tanggal_mulai' => '2026-12-02', 'kelompok' => 'ptk']);

        $this->assertSame(1, PresensiHarian::query()->where('kelompok', 'ptk')->count());
        $this->assertSame([], $this->kejadian);
    }

    public function test_tanpa_alpa_otomatis_siswa_yang_terhapus_tidak_memancarkan_event(): void
    {
        PenempatanRombel::query()->delete();
        $this->tutup('2026-12-01 18:00:00');

        app(HariLiburService::class)->tambah(['nama' => 'Libur', 'tanggal_mulai' => '2026-12-01', 'kelompok' => 'siswa']);

        $this->assertSame([], $this->kejadian);
    }

    public function test_tidak_ada_event_kalau_transaksi_pemanggil_dibatalkan(): void
    {
        $this->tutup('2026-12-01 18:00:00');

        try {
            DB::transaction(function (): void {
                app(HariLiburService::class)->tambah(['nama' => 'Libur', 'tanggal_mulai' => '2026-12-01', 'kelompok' => 'siswa']);
                $this->assertSame(0, PresensiHarian::query()->where('kelompok', 'siswa')->count());

                throw new RuntimeException('batal');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->kejadian);
        $this->assertSame(1, PresensiHarian::query()->where('kelompok', 'siswa')->count());
    }

    private function tutup(string $waktu): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($waktu, 'Asia/Makassar'));
        app(PenutupanPresensiService::class)->jalankan();
    }

    private function siswa(string $nama): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        PenempatanRombel::factory()->for($siswa)->for($this->xa)->create();

        return $siswa;
    }
}
