<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\HariLiburService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PengecualianWaktuPresensiService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * A holiday or a time exception entered for a date that is already closed.
 * 2026-12-01 is a Tuesday; 2026-12-05 and 2026-12-06 are a weekend.
 * Attendance counts from 2026-12-01.
 */
class HariTertutupTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Rombel $xa;

    private Siswa $budi;

    private Ptk $guru;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = $this->siswa('Budi');
        $this->guru = Ptk::factory()->create();
        $this->actingAs(User::factory()->operator()->create());
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_holiday_over_closed_days_removes_only_the_automatic_absences_of_its_group(): void
    {
        $ani = $this->siswa('Ani');
        $this->catatan($ani, '2026-12-01', StatusPresensi::Hadir, SumberPresensi::Scan);
        $manual = $this->catatan($ani, '2026-12-02', StatusPresensi::Alpa, SumberPresensi::Manual);
        $koreksi = $this->catatan($ani, '2026-12-03', StatusPresensi::Alpa, SumberPresensi::Koreksi);
        $this->tutup('2026-12-03 18:00:00');

        app(HariLiburService::class)->tambah(['nama' => 'Libur Mendadak', 'tanggal_mulai' => '2026-12-02', 'tanggal_selesai' => '2026-12-03', 'kelompok' => 'siswa']);

        $this->assertSame(['2026-12-01'], $this->tanggalAlpa($this->budi->id, 'siswa_id'));
        $this->assertSame(['2026-12-02', '2026-12-03'], [$manual->refresh()->tanggal->toDateString(), $koreksi->refresh()->tanggal->toDateString()]);
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03'], $this->tanggalAlpa($this->guru->id, 'ptk_id'));
        $this->assertSame(
            ['2026-12-01 siswa 1 1', '2026-12-01 ptk 1 1', '2026-12-02 siswa 0 0', '2026-12-02 ptk 1 1', '2026-12-03 siswa 0 0', '2026-12-03 ptk 1 1'],
            PenutupanPresensi::query()->orderBy('tanggal')->orderByDesc('kelompok')->get()
                ->map(fn (PenutupanPresensi $baris): string => "{$baris->tanggal->toDateString()} {$baris->kelompok->value} ".(int) $baris->hari_sekolah." {$baris->jumlah_alpa}")->all(),
        );

        $log = Activity::query()->where('event', 'alpa_otomatis_dihapus')->orderBy('id')->get();
        $this->assertSame(
            [['presensi', 'Alpa otomatis dihapus', '2026-12-02', 'siswa', 1], ['presensi', 'Alpa otomatis dihapus', '2026-12-03', 'siswa', 1]],
            $log->map(fn (Activity $baris): array => [$baris->log_name, $baris->description, $baris->properties['tanggal'], $baris->properties['kelompok'], $baris->properties['jumlah']])->all(),
        );
        $this->assertInstanceOf(HariLibur::class, $log[0]->subject);
        $this->assertTrue($log[0]->causer->is(auth()->user()));
    }

    public function test_a_holiday_on_days_not_closed_yet_touches_no_record(): void
    {
        $this->tutup('2026-12-01 18:00:00');

        app(HariLiburService::class)->tambah(['nama' => 'Libur', 'tanggal_mulai' => '2026-12-02', 'tanggal_selesai' => '2026-12-04']);

        $this->assertSame(['2026-12-01'], $this->tanggalAlpa($this->budi->id, 'siswa_id'));
        $this->assertSame(0, Activity::query()->where('event', 'alpa_otomatis_dihapus')->count());
    }

    public function test_a_holiday_over_a_closed_day_without_automatic_absences_logs_nothing(): void
    {
        PenempatanRombel::query()->delete();
        $this->guru->update(['status' => StatusPtk::Pensiun]);
        $this->tutup('2026-12-01 18:00:00');

        app(HariLiburService::class)->tambah(['nama' => 'Libur', 'tanggal_mulai' => '2026-12-01']);

        $this->assertSame([false, false], PenutupanPresensi::query()->orderBy('kelompok')->pluck('hari_sekolah')->all());
        $this->assertSame(0, Activity::query()->where('event', 'alpa_otomatis_dihapus')->count());
    }

    public function test_deleting_a_holiday_over_a_closed_day_is_refused(): void
    {
        $libur = HariLibur::factory()->create(['nama' => 'Libur', 'tanggal_mulai' => '2026-12-02', 'tanggal_selesai' => '2026-12-02', 'kelompok' => null]);
        $this->tutup('2026-12-03 18:00:00');

        $this->assertDitolak(fn () => app(HariLiburService::class)->hapus($libur), '2026-12-02', 'Siswa');

        $this->assertNotNull(HariLibur::query()->find($libur->id));
        $this->assertSame(['2026-12-01', '2026-12-03'], $this->tanggalAlpa($this->budi->id, 'siswa_id'));
    }

    public function test_shortening_a_holiday_over_a_closed_day_is_refused(): void
    {
        $libur = HariLibur::factory()->create(['nama' => 'Libur', 'tanggal_mulai' => '2026-12-02', 'tanggal_selesai' => '2026-12-03', 'kelompok' => 'ptk']);
        $this->tutup('2026-12-04 06:00:00');

        $this->assertDitolak(fn () => app(HariLiburService::class)->ubah($libur, ['nama' => 'Libur', 'tanggal_mulai' => '2026-12-02', 'tanggal_selesai' => '2026-12-02', 'kelompok' => 'ptk']), '2026-12-03', 'Guru dan staf');

        $this->assertSame('2026-12-03', $libur->refresh()->tanggal_selesai->toDateString());
    }

    public function test_an_exception_making_a_closed_weekend_a_school_day_is_refused(): void
    {
        $this->tutup('2026-12-07 06:00:00');

        $this->assertDitolak(fn () => app(PengecualianWaktuPresensiService::class)->tambah($this->pengecualian('2026-12-05')), '2026-12-05', 'Siswa');

        $this->assertSame(0, PengecualianWaktuPresensi::query()->count());
    }

    public function test_an_exception_changing_only_the_times_of_a_closed_school_day_is_saved(): void
    {
        $this->tutup('2026-12-03 18:00:00');

        app(PengecualianWaktuPresensiService::class)->tambah($this->pengecualian('2026-12-02'));

        $this->assertSame(1, PengecualianWaktuPresensi::query()->count());
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03'], $this->tanggalAlpa($this->budi->id, 'siswa_id'));
    }

    public function test_deleting_the_exception_of_a_closed_weekend_school_day_removes_its_automatic_absences(): void
    {
        $pengecualian = PengecualianWaktuPresensi::factory()->create($this->pengecualian('2026-12-05'));
        $this->tutup('2026-12-07 06:00:00');
        $this->assertContains('2026-12-05', $this->tanggalAlpa($this->budi->id, 'siswa_id'));

        app(PengecualianWaktuPresensiService::class)->hapus($pengecualian);

        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'], $this->tanggalAlpa($this->budi->id, 'siswa_id'));
        $this->assertSame(1, Activity::query()->where('event', 'alpa_otomatis_dihapus')->count());
    }

    private function assertDitolak(callable $operasi, string $tanggal, string $kelompok): void
    {
        try {
            $operasi();
            $this->fail('The change was saved.');
        } catch (PelanggaranAturanPresensi $exception) {
            $this->assertSame("Presensi {$kelompok} tanggal {$tanggal} sudah ditutup sebagai hari tanpa sekolah, jadi tidak bisa dijadikan hari sekolah lagi. Kalau memang ada sekolah pada tanggal itu, isi presensi manual.", $exception->getMessage());
        }
    }

    /**
     * @return array<string, string>
     */
    private function pengecualian(string $tanggal): array
    {
        return ['tanggal' => $tanggal, 'kelompok' => 'siswa', 'mulai_masuk' => '06:00', 'batas_masuk' => '07:15', 'mulai_pulang' => '10:00', 'batas_pulang' => '12:00', 'keterangan' => 'Pulang cepat'];
    }

    /**
     * @return list<string>
     */
    private function tanggalAlpa(int $id, string $kolom): array
    {
        return PresensiHarian::query()
            ->where($kolom, $id)
            ->where('status', StatusPresensi::Alpa->value)
            ->orderBy('tanggal')
            ->get()
            ->map(fn (PresensiHarian $rekap): string => $rekap->tanggal->toDateString())
            ->all();
    }

    private function catatan(Siswa $siswa, string $tanggal, StatusPresensi $status, SumberPresensi $sumber): PresensiHarian
    {
        return PresensiHarian::factory()->create([
            'siswa_id' => $siswa->id,
            'tanggal' => $tanggal,
            'status' => $status,
            'sumber' => $sumber,
            'jam_masuk' => $status === StatusPresensi::Hadir ? '07:00:00' : null,
            'jam_pulang' => $status === StatusPresensi::Hadir ? '14:10:00' : null,
            'menit_terlambat' => $status === StatusPresensi::Hadir ? 0 : null,
            'rombel_id' => $this->xa->id,
        ]);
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
