<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\HariWajibPtkService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Tests\TestCase;

/**
 * 2026-12-01 is a Tuesday; the day closes at 17:00 (WITA). Attendance counts
 * from 2026-12-01.
 */
class PenutupanPresensiTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Rombel $xa;

    private Siswa $budi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->mulaiBerlaku('2026-12-01');
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = $this->siswa('Budi');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_after_the_leaving_limit_everyone_expected_without_a_record_is_absent(): void
    {
        $ani = $this->siswa('Ani');
        $hadir = PresensiHarian::factory()->create(['siswa_id' => $ani->id, 'tanggal' => '2026-12-01', 'jam_pulang' => '14:10:00']);
        $lulus = $this->siswa('Lulus');
        $lulus->update(['status' => StatusSiswa::Lulus]);
        Siswa::factory()->create();
        $baru = $this->siswa('Baru');
        $baru->update(['tanggal_masuk' => '2026-12-02']);

        $this->tutup('2026-12-01 17:01:00');

        $alpa = PresensiHarian::query()->where('status', StatusPresensi::Alpa->value)->get();
        $this->assertSame([$this->budi->id], $alpa->pluck('siswa_id')->all());
        $this->assertSame(['2026-12-01', SumberPresensi::Otomatis, $this->xa->id, null, null, null], [$alpa[0]->tanggal->toDateString(), $alpa[0]->sumber, $alpa[0]->rombel_id, $alpa[0]->jam_masuk, $alpa[0]->menit_terlambat, $alpa[0]->dicatat_oleh]);
        $this->assertSame(StatusPresensi::Hadir, $hadir->refresh()->status);
        $this->assertNull($hadir->keterangan);
    }

    public function test_dispensasi_tidak_menjadi_alpa_dan_tidak_diberi_catatan_tanpa_pulang(): void
    {
        $dispensasi = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Dispensasi, 'jam_masuk' => null, 'menit_terlambat' => null, 'keterangan' => 'Lomba debat']);

        $this->tutup('2026-12-01 17:01:00');

        $this->assertSame(0, PresensiHarian::query()->where('status', StatusPresensi::Alpa->value)->count());
        $this->assertSame([StatusPresensi::Dispensasi, 'Lomba debat'], [$dispensasi->refresh()->status, $dispensasi->keterangan]);
    }

    public function test_the_day_is_not_closed_before_the_end_of_the_leaving_limit_minute(): void
    {
        $this->tutup('2026-12-01 17:00:59');

        $this->assertSame(0, PresensiHarian::query()->count());
    }

    public function test_those_who_only_scanned_in_stay_present_with_a_note_once(): void
    {
        $tanpaCatatan = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01']);
        $ani = $this->siswa('Ani');
        $denganCatatan = PresensiHarian::factory()->create(['siswa_id' => $ani->id, 'tanggal' => '2026-12-01', 'keterangan' => 'Kartu tertinggal']);

        $this->tutup('2026-12-01 17:01:00');
        $this->tutup('2026-12-01 18:00:00');

        $this->assertSame([StatusPresensi::Hadir, 'Tidak scan pulang.'], [$tanpaCatatan->refresh()->status, $tanpaCatatan->keterangan]);
        $this->assertSame('Kartu tertinggal. Tidak scan pulang.', $denganCatatan->refresh()->keterangan);
    }

    public function test_running_again_changes_nothing(): void
    {
        $this->tutup('2026-12-01 17:01:00');
        $pertama = PresensiHarian::query()->orderBy('id')->get()->toArray();

        $hasil = $this->tutup('2026-12-01 17:30:00');

        $this->assertSame([], $hasil);
        $this->assertSame($pertama, PresensiHarian::query()->orderBy('id')->get()->toArray());
    }

    /**
     * Another run closes the day between this run's look at the closed days
     * and its own closing: the unique penutupan row makes this run skip it.
     */
    public function test_a_day_closed_meanwhile_by_another_run_is_skipped(): void
    {
        $sudah = false;
        DB::listen(function ($query) use (&$sudah): void {
            if (! $sudah && str_starts_with(strtolower($query->sql), 'select `tanggal`, `kelompok` from `penutupan_presensi`')) {
                $sudah = true;
                DB::table('penutupan_presensi')->insert(['tanggal' => '2026-12-01', 'kelompok' => 'siswa', 'hari_sekolah' => true, 'ditutup_pada' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $hasil = $this->tutup('2026-12-01 17:01:00');

        $this->assertTrue($sudah);
        $this->assertSame(['2026-12-01 ptk'], array_map(fn (array $baris): string => "{$baris['tanggal']} {$baris['kelompok']}", $hasil));
        $this->assertSame(0, PresensiHarian::query()->count());
    }

    /**
     * A holiday saved between this run's look at the schedule and its own
     * closing of the day: the closing reads the schedule again inside its
     * transaction, so the day closes without school and without absences.
     */
    public function test_a_holiday_saved_just_before_the_closing_is_seen_by_it(): void
    {
        $sudah = false;
        DB::listen(function ($query) use (&$sudah): void {
            if (! $sudah && str_contains(strtolower($query->sql), 'from `hari_libur`')) {
                $sudah = true;
                DB::table('hari_libur')->insert(['nama' => 'Libur mendadak', 'tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01', 'kelompok' => null, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->tutup('2026-12-01 17:01:00');

        $this->assertTrue($sudah);
        $this->assertSame(0, PresensiHarian::query()->count());
        $this->assertFalse(PenutupanPresensi::query()->where('kelompok', 'siswa')->sole()->hari_sekolah);
    }

    public function test_days_missed_while_the_cron_was_down_are_caught_up_and_today_waits(): void
    {
        $hasil = $this->tutup('2026-12-04 10:00:00');

        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03'], PresensiHarian::query()->where('siswa_id', $this->budi->id)->orderBy('tanggal')->get()->map(fn (PresensiHarian $rekap): string => $rekap->tanggal->toDateString())->all());
        $this->assertSame(['2026-12-01 siswa', '2026-12-01 ptk', '2026-12-02 siswa', '2026-12-02 ptk', '2026-12-03 siswa', '2026-12-03 ptk'], array_map(fn (array $baris): string => "{$baris['tanggal']} {$baris['kelompok']}", $hasil));
    }

    public function test_nothing_before_the_start_date_and_nothing_without_one(): void
    {
        $this->mulaiBerlaku('2026-12-03');
        $this->tutup('2026-12-03 17:01:00');
        $this->assertSame(['2026-12-03'], PresensiHarian::query()->pluck('tanggal')->map->toDateString()->all());

        PresensiHarian::query()->delete();
        $this->mulaiBerlaku(null);
        $this->assertSame([], $this->tutup('2026-12-10 17:01:00'));
        $this->assertSame(0, PresensiHarian::query()->count());
    }

    public function test_a_holiday_and_a_weekend_give_no_absence_even_when_the_holiday_is_deleted_later(): void
    {
        $libur = HariLibur::factory()->create(['tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01']);

        $this->tutup('2026-12-07 06:00:00');
        $libur->delete();
        $this->tutup('2026-12-07 07:00:00');

        $this->assertSame(['2026-12-02', '2026-12-03', '2026-12-04'], PresensiHarian::query()->where('siswa_id', $this->budi->id)->orderBy('tanggal')->get()->map(fn (PresensiHarian $rekap): string => $rekap->tanggal->toDateString())->all());
    }

    public function test_staff_are_absent_only_on_their_own_days(): void
    {
        $biasa = Ptk::factory()->create();
        $bukanSelasa = Ptk::factory()->create();
        app(HariWajibPtkService::class)->ubah(User::factory()->operator()->create(), $bukanSelasa, ['hari' => [1, 3]]);
        Ptk::factory()->create(['status' => StatusPtk::Pensiun]);

        $this->tutup('2026-12-01 17:01:00');

        $this->assertSame([$biasa->id], PresensiHarian::query()->where('kelompok', KelompokPresensi::Ptk->value)->pluck('ptk_id')->all());
    }

    public function test_bolos_is_never_set_and_every_absence_is_announced(): void
    {
        $kejadian = [];
        EventFacade::listen(PresensiTercatat::class, function (PresensiTercatat $event) use (&$kejadian): void {
            $kejadian[] = [$event->presensiHarianId, $event->jenis];
        });
        $this->siswa('Ani');

        $this->tutup('2026-12-01 17:01:00');

        $alpa = PresensiHarian::query()->where('status', StatusPresensi::Alpa->value)->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $alpa);
        $this->assertSame(array_map(fn (int $id): array => [$id, JenisKejadianPresensi::Alpa], $alpa), $kejadian);
        $this->assertSame(0, PresensiHarian::query()->where('status', StatusPresensi::Bolos->value)->count());
    }

    public function test_the_command_reports_the_closed_days_and_is_scheduled_every_15_minutes(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 17:01:00', 'Asia/Makassar'));

        $this->artisan('simas:tutup-presensi')
            ->expectsOutputToContain('2026-12-01 Siswa: 1 alpa, 0 tanpa scan pulang.')
            ->assertSuccessful();

        $tutup = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'simas:tutup-presensi'));
        $this->assertNotNull($tutup);
        $this->assertSame('*/15 * * * *', $tutup->expression);
        $this->assertTrue($tutup->withoutOverlapping);
        $this->assertSame(10, $tutup->expiresAt);
    }

    /**
     * @return list<array{tanggal: string, kelompok: string, hari_sekolah: bool, alpa: int, tanpa_pulang: int}>
     */
    private function tutup(string $waktu): array
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($waktu, 'Asia/Makassar'));

        return app(PenutupanPresensiService::class)->jalankan();
    }

    private function siswa(string $nama): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        PenempatanRombel::factory()->for($siswa)->for($this->xa)->create();

        return $siswa;
    }

    private function mulaiBerlaku(?string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = $tanggal;
        $pengaturan->save();
    }
}
