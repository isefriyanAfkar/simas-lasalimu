<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Pages\LaporanPresensiHarian;
use App\Filament\Pages\RekapPresensi;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LaporanPresensiPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $petugas;

    private TahunAjaran $tahunAjaran;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
        $this->petugas = Ptk::factory()->create()->user;
        $this->petugas->assignRole(Peran::PetugasPresensi->value);
        $this->tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($this->tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $rombel = Rombel::factory()->for($this->tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $budi = Siswa::factory()->for(User::factory()->state(['name' => 'Budi']))->create();
        PenempatanRombel::factory()->for($budi)->for($rombel)->create();
        PresensiHarian::factory()->create(['siswa_id' => $budi->id, 'tanggal' => '2026-12-01', 'rombel_id' => $rombel->id, 'menit_terlambat' => 7]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_petugas_opens_both_reports_and_a_device_gets_403(): void
    {
        $this->actingAs($this->petugas);
        $this->get(LaporanPresensiHarian::getUrl())->assertOk()->assertSeeText('Laporan Presensi Harian')->assertSeeText('X-A');
        $this->get(RekapPresensi::getUrl())->assertOk()->assertSeeText('Rekap Presensi');

        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        $this->actingAs($perangkat);
        $this->get(LaporanPresensiHarian::getUrl())->assertForbidden();
        $this->get(RekapPresensi::getUrl())->assertForbidden();
    }

    public function test_the_daily_report_shows_today_and_follows_the_chosen_date(): void
    {
        $this->actingAs($this->petugas);

        Livewire::test(LaporanPresensiHarian::class)
            ->assertSet('tanggal', '2026-12-01')
            ->assertViewHas('perRombel', fn (array $baris): bool => $baris[0]['hadir'] === 1 && $baris[0]['terlambat'] === 1)
            ->set('tanggal', '2026-11-30')
            ->assertViewHas('perRombel', []);
    }

    public function test_the_range_report_offers_month_semester_and_school_year(): void
    {
        Semester::query()->where('tahun_ajaran_id', $this->tahunAjaran->id)->delete();
        Semester::factory()->for($this->tahunAjaran)->create(['jenis' => 'ganjil', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2026-12-19', 'status_aktif' => true]);
        $this->actingAs($this->petugas);

        Livewire::test(RekapPresensi::class)
            ->assertSet('dari', '2026-12-01')
            ->assertSet('sampai', '2026-12-01')
            ->call('pilihRentang', 'semester')
            ->assertSet('dari', '2026-07-13')
            ->assertSet('sampai', '2026-12-19')
            ->call('pilihRentang', 'tahun_ajaran')
            ->assertSet('dari', '2026-07-13')
            ->assertSet('sampai', '2027-06-26');
    }

    public function test_laporan_dan_rekap_menampilkan_kolom_dispensasi_dan_dinas_luar(): void
    {
        $budi = Siswa::query()->sole();
        PresensiHarian::factory()->create(['siswa_id' => $budi->id, 'tanggal' => '2026-11-30', 'rombel_id' => Rombel::query()->value('id'), 'status' => 'dispensasi', 'jam_masuk' => null, 'menit_terlambat' => null]);
        $hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        PresensiHarian::factory()->create(['kelompok' => 'ptk', 'siswa_id' => null, 'ptk_id' => $hafida->id, 'rombel_id' => null, 'tanggal' => '2026-11-30', 'status' => 'dinas_luar', 'jam_masuk' => null, 'menit_terlambat' => null]);
        foreach (['siswa', 'ptk'] as $kelompok) {
            PenutupanPresensi::query()->create(['tanggal' => '2026-11-30', 'kelompok' => $kelompok, 'hari_sekolah' => true, 'jumlah_alpa' => 0, 'jumlah_tanpa_pulang' => 0, 'ditutup_pada' => '2026-11-30 17:01:00']);
        }
        $this->actingAs($this->petugas);

        Livewire::test(LaporanPresensiHarian::class)
            ->set('tanggal', '2026-11-30')
            ->assertSeeHtml('<th class="angka">Dispensasi</th>')
            ->assertSeeHtml('<td>Dinas Luar (DL)</td>');

        Livewire::test(RekapPresensi::class)
            ->call('pilihRentang', 'tahun_ajaran')
            ->assertSeeHtml('<th class="angka">Dispensasi</th>')
            ->assertDontSeeHtml('<th class="angka">Dinas Luar (DL)</th>')
            ->set('kelompok', 'ptk')
            ->assertSeeHtml('<th class="angka">Dinas Luar (DL)</th>')
            ->assertSee('Hafida');
    }

    public function test_laporan_dan_rekap_menampilkan_kolom_skorsing_dengan_jumlahnya(): void
    {
        $budi = Siswa::query()->sole();
        SkorsingSiswa::factory()->create(['siswa_id' => $budi->id, 'rombel_id' => Rombel::query()->value('id'), 'tanggal_mulai' => '2026-11-30', 'tanggal_selesai' => '2026-11-30']);
        PenutupanPresensi::query()->create(['tanggal' => '2026-11-30', 'kelompok' => 'siswa', 'hari_sekolah' => true, 'jumlah_alpa' => 0, 'jumlah_tanpa_pulang' => 0, 'ditutup_pada' => '2026-11-30 17:01:00']);
        $this->actingAs($this->petugas);

        Livewire::test(LaporanPresensiHarian::class)
            ->set('tanggal', '2026-11-30')
            ->assertSeeHtml('<th class="angka">Skorsing</th>')
            ->assertViewHas('perRombel', fn (array $baris): bool => $baris[0]['skorsing'] === 1 && $baris[0]['siswa'] === 1);

        Livewire::test(RekapPresensi::class)
            ->call('pilihRentang', 'tahun_ajaran')
            ->assertSeeHtml('<th class="angka">Skorsing</th>')
            ->assertViewHas('perRombel', fn (array $baris): bool => $baris[0]['skorsing'] === 1)
            ->assertViewHas('perOrang', fn (array $baris): bool => $baris[0]['skorsing'] === 1);
    }

    public function test_rekap_menampilkan_strip_untuk_persen_hadir_tanpa_penyebut_dan_angka_untuk_siswa_biasa(): void
    {
        $rombel = Rombel::query()->sole();
        $budi = Siswa::query()->sole();
        $ani = Siswa::factory()->for(User::factory()->state(['name' => 'Ani']))->create();
        PenempatanRombel::factory()->for($ani)->for($rombel)->create();
        PresensiHarian::factory()->create(['siswa_id' => $ani->id, 'tanggal' => '2026-11-30', 'rombel_id' => $rombel->id, 'menit_terlambat' => 0]);
        SkorsingSiswa::factory()->create(['siswa_id' => $budi->id, 'rombel_id' => $rombel->id, 'tanggal_mulai' => '2026-11-30', 'tanggal_selesai' => '2026-11-30']);
        PenutupanPresensi::query()->create(['tanggal' => '2026-11-30', 'kelompok' => 'siswa', 'hari_sekolah' => true, 'jumlah_alpa' => 0, 'jumlah_tanpa_pulang' => 0, 'ditutup_pada' => '2026-11-30 17:01:00']);
        $this->actingAs($this->petugas);

        Livewire::test(RekapPresensi::class)
            ->call('pilihRentang', 'tahun_ajaran')
            ->assertViewHas('perOrang', fn (array $baris): bool => $baris[0]['persen_hadir'] === 100.0 && $baris[1]['persen_hadir'] === null)
            ->assertSeeHtml('<td class="angka">100,0</td>')
            ->assertSeeHtml('<td class="angka">—</td>')
            ->assertDontSeeHtml('<td class="angka">0,0</td>');
    }

    /**
     * Hari ini (2026-12-01) belum ditutup: catatan Budi hari ini (terlambat
     * 7 menit) tidak dihitung, catatan 30 November yang sudah ditutup
     * dihitung, dan layar menyebut sampai kapan rekap dihitung.
     */
    public function test_rekap_berhenti_di_hari_terakhir_yang_sudah_ditutup(): void
    {
        $budi = Siswa::query()->sole();
        PresensiHarian::factory()->create(['siswa_id' => $budi->id, 'tanggal' => '2026-11-30', 'rombel_id' => Rombel::query()->value('id'), 'menit_terlambat' => 0]);
        PenutupanPresensi::query()->create(['tanggal' => '2026-11-30', 'kelompok' => 'siswa', 'hari_sekolah' => true, 'jumlah_alpa' => 0, 'jumlah_tanpa_pulang' => 0, 'ditutup_pada' => '2026-11-30 17:01:00']);
        $this->actingAs($this->petugas);

        Livewire::test(RekapPresensi::class)
            ->call('pilihRentang', 'tahun_ajaran')
            ->assertViewHas('perRombel', fn (array $baris): bool => $baris[0]['hadir'] === 1 && $baris[0]['menit_terlambat'] === 0)
            ->assertSee('Budi')
            ->assertSeeText('Dihitung sampai 30 November 2026, hari terakhir yang sudah ditutup. Kehadiran hari ini dilihat di halaman Laporan Harian.');
    }
}
