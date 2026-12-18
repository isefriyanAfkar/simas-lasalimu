<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Presensi manual Hadir ditolak untuk siswa yang sedang diskors pada
 * tanggal itu (keputusan 18 Desember 2026); status lain tidak berubah.
 * Hari ini Rabu 2026-12-02; presensi berlaku sejak 2026-11-30.
 */
class PresensiManualSkorsingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PESAN = 'Siswa sedang diskors. Batalkan skorsingnya dulu bila keliru.';

    private User $petugas;

    private Siswa $budi;

    private Rombel $xa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 10:00:00', 'Asia/Makassar'));
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-11-30';
        $pengaturan->save();
        $this->petugas = Ptk::factory()->create()->user;
        $this->petugas->assignRole(Peran::PetugasPresensi->value);
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Santoso']))->create();
        PenempatanRombel::factory()->for($this->budi)->for($this->xa)->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_hadir_manual_untuk_siswa_yang_diskors_hari_itu_ditolak_dan_tidak_tersimpan(): void
    {
        $this->diskorsi('2026-11-30', '2026-12-01');

        try {
            $this->service()->catatManual($this->petugas, $this->data());
            $this->fail('Presensi Hadir untuk siswa yang diskors tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['orang_id' => [self::PESAN]], $exception->errors());
        }

        $this->assertSame(0, PresensiHarian::query()->count());
        $this->assertSame(0, Activity::query()->where('event', 'presensi_manual')->count());
    }

    public function test_skorsing_satu_hari_tepat_pada_tanggal_itu_juga_menolak(): void
    {
        $this->diskorsi('2026-12-01', '2026-12-01');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(self::PESAN);

        $this->service()->catatManual($this->petugas, $this->data());
    }

    public function test_hadir_manual_siswa_tanpa_skorsing_lolos(): void
    {
        $rekap = $this->service()->catatManual($this->petugas, $this->data());

        $this->assertSame(StatusPresensi::Hadir, $rekap->status);
        $this->assertSame(1, PresensiHarian::query()->count());
    }

    public function test_hadir_manual_lolos_bila_skorsing_dibatalkan(): void
    {
        SkorsingSiswa::factory()->dibatalkan()->create(['siswa_id' => $this->budi->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-11-30', 'tanggal_selesai' => '2026-12-01']);

        $rekap = $this->service()->catatManual($this->petugas, $this->data());

        $this->assertSame(StatusPresensi::Hadir, $rekap->status);
    }

    public function test_hadir_manual_lolos_bila_tanggal_di_luar_rentang_skorsing(): void
    {
        $this->diskorsi('2026-11-30', '2026-11-30');

        $rekap = $this->service()->catatManual($this->petugas, $this->data());

        $this->assertSame('2026-12-01', $rekap->tanggal->toDateString());
        $this->assertSame(StatusPresensi::Hadir, $rekap->status);
    }

    public function test_hadir_manual_siswa_lain_lolos_saat_siswa_lain_diskors(): void
    {
        $ani = Siswa::factory()->for(User::factory()->state(['name' => 'Ani Lestari']))->create();
        PenempatanRombel::factory()->for($ani)->for($this->xa)->create();
        $this->diskorsi('2026-11-30', '2026-12-01');

        $rekap = $this->service()->catatManual($this->petugas, $this->data(['orang_id' => $ani->id]));

        $this->assertSame($ani->id, $rekap->siswa_id);
    }

    public function test_status_selain_hadir_tetap_lolos_untuk_siswa_yang_diskors(): void
    {
        $this->diskorsi('2026-11-30', '2026-12-01');

        $rekap = $this->service()->catatManual($this->petugas, $this->data(['status' => 'sakit', 'jam_masuk' => null]));

        $this->assertSame(StatusPresensi::Sakit, $rekap->status);
    }

    private function diskorsi(string $mulai, string $selesai): SkorsingSiswa
    {
        return SkorsingSiswa::factory()->create(['siswa_id' => $this->budi->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);
    }

    /**
     * @param  array<string, mixed>  $ubahan
     * @return array<string, mixed>
     */
    private function data(array $ubahan = []): array
    {
        return [...['kelompok' => 'siswa', 'orang_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => 'hadir', 'jam_masuk' => '07:00', 'keterangan' => null], ...$ubahan];
    }

    private function service(): PresensiGerbangService
    {
        return app(PresensiGerbangService::class);
    }
}
