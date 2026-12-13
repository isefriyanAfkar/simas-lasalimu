<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\JadwalPresensi;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\AturanPoinSeeder;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Penutupan gerbang dan jadwal presensi pada hari kerja di jeda antarsemester
 * (di dalam tahun ajaran, di luar rentang semester mana pun, bukan
 * HariLibur): bukan hari sekolah, kecuali ada pengecualian waktu.
 * Ganjil 2026-07-13 sampai 2026-12-18, Genap 2027-01-04 sampai 2027-06-26;
 * jeda 19 Desember sampai 3 Januari. 2026-12-22 hari Selasa.
 */
class PenutupanJedaSemesterTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Siswa $budi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->seed(AturanPoinSeeder::class);

        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2026-12-18', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->genap()->create(['tanggal_mulai' => '2027-01-04', 'tanggal_selesai' => '2027-06-26']);
        $rombel = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = Siswa::factory()->for(User::factory()->state(['name' => 'Budi']))->create();
        PenempatanRombel::factory()->for($this->budi)->for($rombel)->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_kontrol_hari_kerja_di_dalam_semester_membuat_alpa_dan_poin(): void
    {
        $this->atur('2026-12-15');

        $this->tutup('2026-12-15 17:01:00');

        $this->assertSame(1, PresensiHarian::query()->where('status', StatusPresensi::Alpa->value)->count());
        $this->assertSame(1, CatatanPoin::query()->where('siswa_id', $this->budi->id)->count());
    }

    public function test_hari_kerja_di_jeda_antarsemester_tidak_membuat_alpa_dan_poin(): void
    {
        $this->atur('2026-12-22');

        $this->tutup('2026-12-22 17:01:00');

        $this->assertSame(
            ['alpa' => 0, 'poin' => 0],
            [
                'alpa' => PresensiHarian::query()->where('status', StatusPresensi::Alpa->value)->count(),
                'poin' => CatatanPoin::query()->where('siswa_id', $this->budi->id)->count(),
            ],
            'Hari kerja di jeda antarsemester seharusnya bukan hari sekolah.',
        );
    }

    public function test_jadwal_presensi_di_jeda_bukan_hari_sekolah_dan_di_dalam_semester_hari_sekolah(): void
    {
        $jadwal = app(JadwalPresensi::class);

        foreach (KelompokPresensi::cases() as $kelompok) {
            $this->assertFalse($jadwal->untuk($kelompok, '2026-12-22')->hariSekolah(), "{$kelompok->value} di jeda");
            $this->assertFalse($jadwal->untuk($kelompok, '2026-12-19')->hariSekolah(), "{$kelompok->value} hari pertama jeda");
            $this->assertFalse($jadwal->untuk($kelompok, '2027-01-03')->hariSekolah(), "{$kelompok->value} hari terakhir jeda");
            $this->assertTrue($jadwal->untuk($kelompok, '2026-12-15')->hariSekolah(), "{$kelompok->value} di dalam semester");
            $this->assertTrue($jadwal->untuk($kelompok, '2026-12-18')->hariSekolah(), "{$kelompok->value} hari terakhir semester");
            $this->assertTrue($jadwal->untuk($kelompok, '2027-01-04')->hariSekolah(), "{$kelompok->value} hari pertama semester berikutnya");
        }
    }

    public function test_pengecualian_waktu_di_hari_jeda_tetap_menjadi_hari_sekolah(): void
    {
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-22', 'kelompok' => KelompokPresensi::Siswa]);

        $jadwal = app(JadwalPresensi::class)->untuk(KelompokPresensi::Siswa, '2026-12-22');

        $this->assertTrue($jadwal->hariSekolah());
        $this->assertNotNull($jadwal->pengecualian);
        $this->assertFalse(app(JadwalPresensi::class)->untuk(KelompokPresensi::Ptk, '2026-12-22')->hariSekolah());
    }

    public function test_libur_di_hari_jeda_tetap_dibaca_sebagai_libur(): void
    {
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-22', 'tanggal_selesai' => '2026-12-22', 'kelompok' => null]);

        $jadwal = app(JadwalPresensi::class)->untuk(KelompokPresensi::Siswa, '2026-12-22');

        $this->assertFalse($jadwal->hariSekolah());
        $this->assertNotNull($jadwal->libur);
    }

    public function test_hari_kerja_tanpa_semester_hanya_untuk_hari_sekolah_di_luar_semester(): void
    {
        $jadwal = app(JadwalPresensi::class);

        $this->assertTrue($jadwal->hariKerjaTanpaSemester('2026-12-22'), 'Selasa di jeda');
        $this->assertFalse($jadwal->hariKerjaTanpaSemester('2026-12-20'), 'Minggu di jeda bukan hari kerja');
        $this->assertFalse($jadwal->hariKerjaTanpaSemester('2026-12-15'), 'Di dalam semester');
        $this->assertTrue($jadwal->hariKerjaTanpaSemester('2027-07-06'), 'Selasa sesudah semua semester');
    }

    public function test_libur_atau_pengecualian_di_hari_jeda_bukan_hari_kerja_tanpa_semester(): void
    {
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-22', 'tanggal_selesai' => '2026-12-22', 'kelompok' => null]);
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-23', 'kelompok' => KelompokPresensi::Siswa]);
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-23', 'tanggal_selesai' => '2026-12-23', 'kelompok' => KelompokPresensi::Ptk]);

        $jadwal = app(JadwalPresensi::class);

        $this->assertFalse($jadwal->hariKerjaTanpaSemester('2026-12-22'), 'Libur untuk semua kelompok');
        $this->assertFalse($jadwal->hariKerjaTanpaSemester('2026-12-23'), 'Siswa punya pengecualian, PTK libur');
    }

    private function atur(string $mulai): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = $mulai;
        $pengaturan->poin_mulai_berlaku = $mulai;
        $pengaturan->save();
    }

    private function tutup(string $waktu): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($waktu, 'Asia/Makassar'));
        app(PenutupanPresensiService::class)->jalankan();
    }
}
