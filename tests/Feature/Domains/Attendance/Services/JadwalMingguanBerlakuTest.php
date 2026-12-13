<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\JadwalPresensi;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Attendance\Services\WaktuPresensiService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Saturday becomes a school day for students from next week (Monday
 * 2026-12-14), and Monday's arrival limit moves to 08:00 from the same
 * date. Days before that keep the weekly times that held on them.
 * Today is Wednesday 2026-12-09; attendance counts from 2026-12-01.
 */
class JadwalMingguanBerlakuTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Siswa $budi;

    private Rombel $xa;

    private User $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = Siswa::factory()->create();
        PenempatanRombel::factory()->for($this->budi)->for($this->xa)->create();
        $this->petugas = Ptk::factory()->create()->user;
        $this->petugas->assignRole(Peran::PetugasPresensi->value);
        $this->sekarang('2026-12-04 18:00:00');
        app(PenutupanPresensiService::class)->jalankan();
        $this->sekarang('2026-12-09 10:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_past_saturday_takes_no_manual_entry(): void
    {
        $this->ubahMulaiMingguDepan();

        try {
            app(PresensiGerbangService::class)->catatManual($this->petugas, ['kelompok' => 'siswa', 'orang_id' => $this->budi->id, 'tanggal' => '2026-12-05', 'status' => 'hadir', 'jam_masuk' => '07:00', 'keterangan' => null]);
            $this->fail('A manual entry was saved on a past Saturday.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal' => ['Tanggal itu bukan hari sekolah.']], $exception->errors());
        }
    }

    public function test_the_catch_up_closing_keeps_a_past_saturday_without_school(): void
    {
        $this->ubahMulaiMingguDepan();

        $this->sekarang('2026-12-09 18:00:00');
        app(PenutupanPresensiService::class)->jalankan();

        $this->assertFalse(PenutupanPresensi::query()->where('tanggal', '2026-12-05')->where('kelompok', 'siswa')->sole()->hari_sekolah);
        $this->assertSame(0, PresensiHarian::query()->where('tanggal', '2026-12-05')->count());
    }

    public function test_a_correction_of_a_past_monday_counts_with_that_monday_limit(): void
    {
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-07', 'jam_masuk' => '07:20:00', 'menit_terlambat' => 5, 'rombel_id' => $this->xa->id]);
        $this->ubahMulaiMingguDepan();

        app(PresensiGerbangService::class)->koreksi($this->petugas, $rekap, ['status' => 'hadir', 'jam_masuk' => '07:25', 'alasan' => 'Jam salah ketik']);

        $this->assertSame(10, $rekap->refresh()->menit_terlambat);
    }

    public function test_the_reports_of_past_days_do_not_change(): void
    {
        $laporan = app(PresensiGerbang::class);
        $rekapSebelum = $laporan->rekapPerRombel('2026-12-01', '2026-12-08');
        $orangSebelum = $laporan->rekapPerOrang(KelompokPresensi::Siswa, '2026-12-01', '2026-12-08', null);

        $this->ubahMulaiMingguDepan();

        $this->assertSame($rekapSebelum, $laporan->rekapPerRombel('2026-12-01', '2026-12-08'));
        $this->assertSame($orangSebelum, $laporan->rekapPerOrang(KelompokPresensi::Siswa, '2026-12-01', '2026-12-08', null));
        $this->assertSame([], $laporan->harianPerRombel('2026-12-05'));
    }

    public function test_the_new_saturday_holds_from_next_week(): void
    {
        $this->ubahMulaiMingguDepan();

        $this->assertTrue(app(JadwalPresensi::class)->untuk(KelompokPresensi::Siswa, '2026-12-19')->hariSekolah());
        $this->assertSame('08:00:00', app(JadwalPresensi::class)->untuk(KelompokPresensi::Siswa, '2026-12-14')->jam?->batasMasuk);
        $this->assertSame(StatusPresensi::Alpa, PresensiHarian::query()->where('tanggal', '2026-12-04')->where('siswa_id', $this->budi->id)->sole()->status);
    }

    private function ubahMulaiMingguDepan(): void
    {
        $layanan = app(WaktuPresensiService::class);
        $awal = fn (Hari $hari): WaktuPresensi => WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', $hari->value)->whereNull('berlaku_mulai')->sole();

        $layanan->ubah($awal(Hari::Sabtu), ['hari_sekolah' => true, 'mulai_masuk' => '06:00', 'batas_masuk' => '07:00', 'mulai_pulang' => '11:00', 'batas_pulang' => '12:00', 'berlaku_mulai' => '2026-12-14']);
        $layanan->ubah($awal(Hari::Senin), ['hari_sekolah' => true, 'mulai_masuk' => '06:00', 'batas_masuk' => '08:00', 'mulai_pulang' => '14:00', 'batas_pulang' => '17:00', 'berlaku_mulai' => '2026-12-14']);
    }

    private function sekarang(string $waktu): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($waktu, 'Asia/Makassar'));
    }
}
