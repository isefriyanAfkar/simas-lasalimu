<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The reports, read only through PresensiGerbang. X-A has Budi, Ani and
 * Citra; X-B has Dodi. Today is 2026-12-01.
 */
class PresensiGerbangTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Rombel $xa;

    private Rombel $xb;

    /**
     * @var array<string, Siswa>
     */
    private array $siswa = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->xb = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'B']);

        foreach (['Budi' => $this->xa, 'Ani' => $this->xa, 'Citra' => $this->xa, 'Dodi' => $this->xb] as $nama => $rombel) {
            $this->siswa[$nama] = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
            PenempatanRombel::factory()->for($this->siswa[$nama])->for($rombel)->create();
        }
    }

    public function test_the_daily_report_counts_each_status_per_rombel_and_who_is_not_recorded_yet(): void
    {
        $this->rekap('Budi', '2026-12-01', StatusPresensi::Hadir, 0);
        $this->rekap('Ani', '2026-12-01', StatusPresensi::Hadir, 12);
        $this->rekap('Dodi', '2026-12-01', StatusPresensi::Sakit);
        $this->rekap('Citra', '2026-11-30', StatusPresensi::Alpa);

        $laporan = app(PresensiGerbang::class)->harianPerRombel('2026-12-01');

        $this->assertSame([
            ['rombel_id' => $this->xa->id, 'rombel' => 'X-A', 'siswa' => 3, 'hadir' => 2, 'terlambat' => 1, 'dispensasi' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 0, 'belum' => 1],
            ['rombel_id' => $this->xb->id, 'rombel' => 'X-B', 'siswa' => 1, 'hadir' => 0, 'terlambat' => 0, 'dispensasi' => 0, 'izin' => 0, 'sakit' => 1, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 0, 'belum' => 0],
        ], $laporan);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * A past day counts each record in the rombel stored on it, not the
     * placements of today: Dodi was in X-A on 2026-11-30 before moving to
     * X-B, and Citra, who has no record that day, is not "belum".
     */
    public function test_the_daily_report_of_a_past_day_counts_by_the_rombel_stored_on_each_record(): void
    {
        $this->rekap('Budi', '2026-11-30', StatusPresensi::Hadir, 4);
        $this->rekap('Dodi', '2026-11-30', StatusPresensi::Alpa);
        PresensiHarian::query()->where('siswa_id', $this->siswa['Dodi']->id)->update(['rombel_id' => $this->xa->id]);

        $laporan = app(PresensiGerbang::class)->harianPerRombel('2026-11-30');

        $this->assertSame([
            ['rombel_id' => $this->xa->id, 'rombel' => 'X-A', 'siswa' => 2, 'hadir' => 1, 'terlambat' => 1, 'dispensasi' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 1, 'bolos' => 0, 'skorsing' => 0, 'belum' => 0],
        ], $laporan);
    }

    public function test_the_daily_staff_report_lists_every_active_staff_member_with_their_record(): void
    {
        $hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        $agus = Ptk::factory()->for(User::factory()->state(['name' => 'Agus']))->create();
        PresensiHarian::factory()->create(['kelompok' => KelompokPresensi::Ptk, 'siswa_id' => null, 'ptk_id' => $hafida->id, 'tanggal' => '2026-12-01', 'jam_masuk' => '07:20:00', 'menit_terlambat' => 5]);
        PresensiHarian::factory()->create(['kelompok' => KelompokPresensi::Ptk, 'siswa_id' => null, 'ptk_id' => $agus->id, 'tanggal' => '2026-11-30']);
        Ptk::factory()->for(User::factory()->state(['name' => 'Pensiunan']))->create(['status' => StatusPtk::Pensiun]);

        $this->assertSame([
            ['ptk_id' => $agus->id, 'nama' => 'Agus', 'status' => null, 'jam_masuk' => null, 'jam_pulang' => null, 'menit_terlambat' => null],
            ['ptk_id' => $hafida->id, 'nama' => 'Hafida', 'status' => 'hadir', 'jam_masuk' => '07:20:00', 'jam_pulang' => null, 'menit_terlambat' => 5],
        ], app(PresensiGerbang::class)->harianPtk('2026-12-01'));
    }

    /**
     * Minutes late count only on hadir days (a bolos day keeps its own time
     * but is not "late"); the rombel filter keeps Dodi of X-B out.
     */
    public function test_the_range_report_per_person_sums_each_status_and_the_minutes_late(): void
    {
        $this->rekap('Budi', '2026-12-01', StatusPresensi::Hadir, 10);
        $this->rekap('Budi', '2026-12-02', StatusPresensi::Hadir, 5);
        $this->rekap('Budi', '2026-12-03', StatusPresensi::Sakit);
        $this->rekap('Budi', '2026-12-04', StatusPresensi::Alpa);
        $this->rekap('Budi', '2026-12-10', StatusPresensi::Bolos);
        $this->rekap('Ani', '2026-12-01', StatusPresensi::Hadir, 0);
        $this->rekap('Ani', '2026-12-02', StatusPresensi::Bolos, 20);
        $this->rekap('Dodi', '2026-12-01', StatusPresensi::Hadir, 0);

        $laporan = app(PresensiGerbang::class)->rekapPerOrang(KelompokPresensi::Siswa, '2026-12-01', '2026-12-04', $this->xa->id);

        $this->assertSame([
            ['id' => $this->siswa['Ani']->id, 'nama' => "Ani (NIS {$this->siswa['Ani']->nis})", 'hadir' => 1, 'terlambat' => 0, 'menit_terlambat' => 0, 'dinas_luar' => 0, 'dispensasi' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 1, 'skorsing' => 0, 'persen_hadir' => 50.0],
            ['id' => $this->siswa['Budi']->id, 'nama' => "Budi (NIS {$this->siswa['Budi']->nis})", 'hadir' => 2, 'terlambat' => 2, 'menit_terlambat' => 15, 'dinas_luar' => 0, 'dispensasi' => 0, 'izin' => 0, 'sakit' => 1, 'alpa' => 1, 'bolos' => 0, 'skorsing' => 0, 'persen_hadir' => 50.0],
        ], $laporan);
    }

    public function test_the_range_report_per_rombel_counts_records_by_the_rombel_of_their_day(): void
    {
        $this->rekap('Budi', '2026-12-01', StatusPresensi::Hadir, 0);
        $this->rekap('Dodi', '2026-12-01', StatusPresensi::Alpa);
        PenempatanRombel::query()->where('siswa_id', $this->siswa['Budi']->id)->update(['rombel_id' => $this->xb->id]);
        $this->rekap('Budi', '2026-12-02', StatusPresensi::Izin);

        $laporan = app(PresensiGerbang::class)->rekapPerRombel('2026-12-01', '2026-12-31');

        $this->assertSame([
            ['rombel_id' => $this->xa->id, 'rombel' => 'X-A', 'hadir' => 1, 'terlambat' => 0, 'menit_terlambat' => 0, 'dinas_luar' => 0, 'dispensasi' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 0, 'persen_hadir' => 100.0],
            ['rombel_id' => $this->xb->id, 'rombel' => 'X-B', 'hadir' => 0, 'terlambat' => 0, 'menit_terlambat' => 0, 'dinas_luar' => 0, 'dispensasi' => 0, 'izin' => 1, 'sakit' => 0, 'alpa' => 1, 'bolos' => 0, 'skorsing' => 0, 'persen_hadir' => 0.0],
        ], $laporan);
    }

    public function test_dinas_luar_dan_dispensasi_dihitung_hadir_dan_hanya_untuk_kelompoknya(): void
    {
        $this->assertSame(
            ['Hadir' => true, 'Izin' => false, 'Sakit' => false, 'Alpa' => false, 'Bolos' => false, 'Dinas Luar (DL)' => true, 'Dispensasi' => true],
            collect(StatusPresensi::cases())->mapWithKeys(fn (StatusPresensi $status): array => [$status->label() => $status->dihitungHadir()])->all(),
        );
        $this->assertSame(
            ['hadir' => [true, true], 'izin' => [true, true], 'sakit' => [true, true], 'alpa' => [true, true], 'bolos' => [true, true], 'dinas_luar' => [false, true], 'dispensasi' => [true, false]],
            collect(StatusPresensi::cases())->mapWithKeys(fn (StatusPresensi $status): array => [$status->value => [$status->bolehUntuk(KelompokPresensi::Siswa), $status->bolehUntuk(KelompokPresensi::Ptk)]])->all(),
        );
    }

    public function test_status_ptk_pada_satu_tanggal_dengan_keterangannya(): void
    {
        $hafida = Ptk::factory()->create();
        $agus = Ptk::factory()->create();
        $tanpaCatatan = Ptk::factory()->create();
        PresensiHarian::factory()->create(['kelompok' => KelompokPresensi::Ptk, 'siswa_id' => null, 'ptk_id' => $hafida->id, 'rombel_id' => null, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::DinasLuar, 'jam_masuk' => null, 'menit_terlambat' => null, 'keterangan' => 'Pendamping lomba']);
        PresensiHarian::factory()->create(['kelompok' => KelompokPresensi::Ptk, 'siswa_id' => null, 'ptk_id' => $agus->id, 'rombel_id' => null, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Hadir, 'jam_masuk' => '07:00:00', 'menit_terlambat' => 0]);
        PresensiHarian::factory()->create(['kelompok' => KelompokPresensi::Ptk, 'siswa_id' => null, 'ptk_id' => $agus->id, 'rombel_id' => null, 'tanggal' => '2026-11-30', 'status' => StatusPresensi::Sakit, 'jam_masuk' => null, 'menit_terlambat' => null]);

        $this->assertSame([], app(PresensiGerbang::class)->statusPtkPada('2026-12-01', []));
        $this->assertSame([
            $hafida->id => ['status' => StatusPresensi::DinasLuar, 'keterangan' => 'Pendamping lomba'],
            $agus->id => ['status' => StatusPresensi::Hadir, 'keterangan' => null],
        ], app(PresensiGerbang::class)->statusPtkPada('2026-12-01', [$hafida->id, $agus->id, $tanpaCatatan->id]));
    }

    public function test_persen_hadir_ptk_tidak_turun_karena_dinas_luar(): void
    {
        $hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();

        foreach (['2026-12-01' => StatusPresensi::Hadir, '2026-12-02' => StatusPresensi::DinasLuar, '2026-12-03' => StatusPresensi::Izin] as $tanggal => $status) {
            PresensiHarian::factory()->create(['kelompok' => KelompokPresensi::Ptk, 'siswa_id' => null, 'ptk_id' => $hafida->id, 'rombel_id' => null, 'tanggal' => $tanggal, 'status' => $status, 'jam_masuk' => $status === StatusPresensi::Hadir ? '07:00:00' : null, 'menit_terlambat' => $status === StatusPresensi::Hadir ? 0 : null]);
        }

        $this->assertSame([
            ['id' => $hafida->id, 'nama' => 'Hafida', 'hadir' => 1, 'terlambat' => 0, 'menit_terlambat' => 0, 'dinas_luar' => 1, 'dispensasi' => 0, 'izin' => 1, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 0, 'persen_hadir' => 66.7],
        ], app(PresensiGerbang::class)->rekapPerOrang(KelompokPresensi::Ptk, '2026-12-01', '2026-12-31', null));
    }

    public function test_persen_hadir_siswa_tidak_turun_karena_dispensasi_dan_laporan_harian_menghitungnya(): void
    {
        $this->rekap('Budi', '2026-12-01', StatusPresensi::Dispensasi);
        $this->rekap('Budi', '2026-12-02', StatusPresensi::Hadir, 0);
        $this->rekap('Ani', '2026-12-01', StatusPresensi::Hadir, 0);

        $laporan = app(PresensiGerbang::class);

        $this->assertSame(
            ['id' => $this->siswa['Budi']->id, 'nama' => "Budi (NIS {$this->siswa['Budi']->nis})", 'hadir' => 1, 'terlambat' => 0, 'menit_terlambat' => 0, 'dinas_luar' => 0, 'dispensasi' => 1, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 0, 'persen_hadir' => 100.0],
            $laporan->rekapPerOrang(KelompokPresensi::Siswa, '2026-12-01', '2026-12-31', $this->xa->id)[1],
        );
        $this->assertSame(
            ['rombel_id' => $this->xa->id, 'rombel' => 'X-A', 'hadir' => 2, 'terlambat' => 0, 'menit_terlambat' => 0, 'dinas_luar' => 0, 'dispensasi' => 1, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 0, 'persen_hadir' => 100.0],
            $laporan->rekapPerRombel('2026-12-01', '2026-12-31')[0],
        );
        $this->assertSame(
            ['rombel_id' => $this->xa->id, 'rombel' => 'X-A', 'siswa' => 3, 'hadir' => 1, 'terlambat' => 0, 'dispensasi' => 1, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 0, 'belum' => 1],
            $laporan->harianPerRombel('2026-12-01')[0],
        );
    }

    /**
     * Rekap rentang berhenti di hari terakhir yang sudah ditutup bagi
     * kelompok itu; hari ini (2026-12-01) belum ditutup.
     */
    public function test_rentang_rekap_berhenti_di_hari_terakhir_yang_sudah_ditutup(): void
    {
        foreach (['2026-11-27', '2026-11-28', '2026-11-30'] as $tanggal) {
            PenutupanPresensi::query()->create(['tanggal' => $tanggal, 'kelompok' => 'siswa', 'hari_sekolah' => true, 'jumlah_alpa' => 0, 'jumlah_tanpa_pulang' => 0, 'ditutup_pada' => "{$tanggal} 17:01:00"]);
        }

        $laporan = app(PresensiGerbang::class);

        $this->assertSame(['dari' => '2026-11-01', 'sampai' => '2026-11-30', 'dipotong' => true], $laporan->rentangDitutup(KelompokPresensi::Siswa, '2026-11-01', '2026-12-31'));
        $this->assertSame(['dari' => '2026-11-01', 'sampai' => '2026-11-15', 'dipotong' => false], $laporan->rentangDitutup(KelompokPresensi::Siswa, '2026-11-01', '2026-11-15'));
        $this->assertSame(['dari' => '2026-11-01', 'sampai' => '2026-10-31', 'dipotong' => true], $laporan->rentangDitutup(KelompokPresensi::Ptk, '2026-11-01', '2026-11-30'));
    }

    public function test_the_reports_use_the_same_number_of_queries_however_many_rombel_and_people(): void
    {
        foreach (['Budi', 'Ani', 'Citra', 'Dodi'] as $nama) {
            $this->rekap($nama, '2026-12-01', StatusPresensi::Hadir, 3);
        }

        Ptk::factory()->count(2)->create();
        $sedikit = $this->hitungKueri();

        foreach (['C', 'D', 'E'] as $penanda) {
            $rombel = Rombel::factory()->for($this->xa->tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => $penanda]);

            foreach (range(1, 3) as $urutan) {
                $nama = "{$penanda}{$urutan}";
                $this->siswa[$nama] = Siswa::factory()->create();
                PenempatanRombel::factory()->for($this->siswa[$nama])->for($rombel)->create();
                $this->rekap($nama, '2026-12-01', StatusPresensi::Sakit);
            }
        }

        Ptk::factory()->count(5)->create();

        $this->assertSame($sedikit, $this->hitungKueri());
        $this->assertSame(['harian' => 6, 'ptk' => 2, 'orang' => 4, 'rombel' => 3], $sedikit);
    }

    /**
     * @return array{harian: int, ptk: int, orang: int, rombel: int}
     */
    private function hitungKueri(): array
    {
        $laporan = app(PresensiGerbang::class);
        $hitung = function (callable $baca): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $baca();
            $jumlah = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $jumlah;
        };

        return [
            'harian' => $hitung(fn () => $laporan->harianPerRombel('2026-12-01')),
            'ptk' => $hitung(fn () => $laporan->harianPtk('2026-12-01')),
            'orang' => $hitung(fn () => $laporan->rekapPerOrang(KelompokPresensi::Siswa, '2026-12-01', '2026-12-31', null)),
            'rombel' => $hitung(fn () => $laporan->rekapPerRombel('2026-12-01', '2026-12-31')),
        ];
    }

    private function rekap(string $nama, string $tanggal, StatusPresensi $status, ?int $menit = null): void
    {
        $siswa = $this->siswa[$nama];

        PresensiHarian::factory()->create([
            'siswa_id' => $siswa->id,
            'tanggal' => $tanggal,
            'status' => $status,
            'jam_masuk' => $menit === null ? null : '07:00:00',
            'menit_terlambat' => $menit,
            'rombel_id' => PenempatanRombel::query()->where('siswa_id', $siswa->id)->value('rombel_id'),
        ]);
    }
}
