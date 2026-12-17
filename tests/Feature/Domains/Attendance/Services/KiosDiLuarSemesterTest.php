<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\HasilScan;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\HasilPindai;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Perilaku kios presensi gerbang di luar semester dan tanpa tahun ajaran
 * aktif. Semester berjalan 2026-07-13 sampai 2027-06-26; 2027-07-06 adalah
 * hari Selasa di luar semester mana pun, dan 2026-12-01 hari Selasa biasa.
 * Jam bawaan: masuk dibuka 06:00, pulang ditutup 17:00 (WITA).
 */
class KiosDiLuarSemesterTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $perangkat;

    private Siswa $budi;

    private Ptk $hafida;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-11-30';
        $pengaturan->save();
        $this->perangkat = User::factory()->create();
        $this->perangkat->assignRole(Peran::PerangkatPresensi->value);
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $rombel = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Santoso']))->create();
        PenempatanRombel::factory()->for($this->budi)->for($rombel)->create();
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $this->budi->id]);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        KartuPresensi::factory()->create(['kode' => '0987654321', 'siswa_id' => null, 'ptk_id' => $this->hafida->id, 'jenis' => JenisKartu::Rfid]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_siswa_yang_tap_pada_hari_kerja_di_luar_semester_ditolak_tanpa_presensi_baru(): void
    {
        $hasil = $this->pindai('2027-07-06 07:00:00', '0012345678');

        $this->assertFalse($hasil->diterima);
        $this->assertSame(HasilScan::Ditolak, $hasil->hasil);
        $this->assertSame('Hari ini bukan hari sekolah.', $hasil->pesan);
        $this->assertSame(0, PresensiHarian::query()->count());
    }

    public function test_ptk_yang_tap_pada_hari_kerja_di_luar_semester_ditolak(): void
    {
        $hasil = $this->pindai('2027-07-06 07:00:00', '0987654321');

        $this->assertFalse($hasil->diterima);
        $this->assertSame('Hari ini bukan hari sekolah.', $hasil->pesan);
        $this->assertSame(0, PresensiHarian::query()->count());
    }

    public function test_siswa_yang_tap_di_luar_semester_diterima_bila_ada_pengecualian_waktu(): void
    {
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2027-07-06', 'kelompok' => KelompokPresensi::Siswa, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '14:00:00', 'batas_pulang' => '17:00:00']);

        $hasil = $this->pindai('2027-07-06 07:00:00', '0012345678');

        $this->assertTrue($hasil->diterima);
        $this->assertSame(HasilScan::Masuk, $hasil->hasil);
        $this->assertSame(1, PresensiHarian::query()->where('siswa_id', $this->budi->id)->count());
    }

    public function test_ptk_yang_tap_di_luar_semester_diterima_bila_ada_pengecualian_waktu(): void
    {
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2027-07-06', 'kelompok' => KelompokPresensi::Ptk, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '14:00:00', 'batas_pulang' => '17:00:00']);

        $hasil = $this->pindai('2027-07-06 07:00:00', '0987654321');

        $this->assertTrue($hasil->diterima);
        $this->assertSame(HasilScan::Masuk, $hasil->hasil);
        $this->assertSame(1, PresensiHarian::query()->where('ptk_id', $this->hafida->id)->count());
    }

    public function test_tanpa_tahun_ajaran_aktif_siswa_ditolak_karena_belum_punya_rombel(): void
    {
        $this->tanpaTahunAjaranAktif();

        $hasil = $this->pindai('2026-12-01 07:00:00', '0012345678');

        $this->assertFalse($hasil->diterima);
        $this->assertSame('Budi Santoso belum punya rombel di tahun ajaran aktif.', $hasil->pesan);
        $this->assertSame(0, PresensiHarian::query()->count());
    }

    public function test_tanpa_tahun_ajaran_aktif_ptk_ditolak_karena_bukan_hari_sekolah(): void
    {
        $this->tanpaTahunAjaranAktif();

        $hasil = $this->pindai('2026-12-01 07:00:00', '0987654321');

        $this->assertFalse($hasil->diterima);
        $this->assertSame('Hari ini bukan hari sekolah.', $hasil->pesan);
        $this->assertSame(0, PresensiHarian::query()->count());
    }

    private function tanpaTahunAjaranAktif(): void
    {
        Semester::query()->delete();
        TahunAjaran::query()->update(['status_aktif' => false]);
    }

    private function pindai(string $waktu, string $kode): HasilPindai
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($waktu, 'Asia/Makassar'));

        return app(PresensiGerbangService::class)->pindai($this->perangkat, $kode);
    }
}
