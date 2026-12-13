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
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Skorsing di laporan gerbang (PresensiGerbang): kolom skorsing dibaca dari
 * kontrak SkorsingPresensi, bukan dari status tersimpan, dan hari skorsing
 * keluar dari semua kolom status dan dari penyebut persen hadir. Hari ini
 * Selasa 2026-12-01; X-A berisi Budi, Ani, Citra, dan X-B berisi Dodi.
 */
class SkorsingRekapGerbangTest extends TestCase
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
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->xb = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'B']);

        foreach (['Budi' => $this->xa, 'Ani' => $this->xa, 'Citra' => $this->xa, 'Dodi' => $this->xb] as $nama => $rombel) {
            $this->siswa[$nama] = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
            PenempatanRombel::factory()->for($this->siswa[$nama])->for($rombel)->create();
        }
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_laporan_harian_hari_ini_menghitung_skorsing_di_luar_belum_dan_baris_kios_tidak_dihitung_hadir(): void
    {
        $this->diskorsi('Budi', '2026-12-01', '2026-12-01');
        $this->diskorsi('Citra', '2026-11-30', '2026-12-02');
        $this->rekap('Ani', '2026-12-01', StatusPresensi::Hadir);
        $this->rekap('Citra', '2026-12-01', StatusPresensi::Hadir);

        $laporan = app(PresensiGerbang::class)->harianPerRombel('2026-12-01');

        $this->assertSame([
            ['rombel_id' => $this->xa->id, 'rombel' => 'X-A', 'siswa' => 3, 'hadir' => 1, 'terlambat' => 0, 'dispensasi' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 2, 'belum' => 0],
            ['rombel_id' => $this->xb->id, 'rombel' => 'X-B', 'siswa' => 1, 'hadir' => 0, 'terlambat' => 0, 'dispensasi' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 0, 'belum' => 1],
        ], $laporan);
    }

    public function test_laporan_harian_hari_lampau_menghitung_skorsing_juga_tanpa_catatan_dan_membuang_baris_kios(): void
    {
        $this->diskorsi('Budi', '2026-11-30', '2026-11-30');
        $this->diskorsi('Citra', '2026-11-30', '2026-11-30');
        $this->rekap('Ani', '2026-11-30', StatusPresensi::Hadir);
        $this->rekap('Citra', '2026-11-30', StatusPresensi::Hadir);

        $laporan = app(PresensiGerbang::class)->harianPerRombel('2026-11-30');

        $this->assertSame([
            ['rombel_id' => $this->xa->id, 'rombel' => 'X-A', 'siswa' => 3, 'hadir' => 1, 'terlambat' => 0, 'dispensasi' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => 2, 'belum' => 0],
        ], $laporan);
    }

    public function test_laporan_harian_hari_lampau_tanpa_sekolah_tidak_menampilkan_rombel_karena_skorsing(): void
    {
        $this->diskorsi('Budi', '2026-11-26', '2026-12-03');

        $this->assertSame([], app(PresensiGerbang::class)->harianPerRombel('2026-11-28'));
    }

    public function test_siswa_yang_pindah_rombel_sesudah_diskors_tetap_dihitung_di_rombel_saat_skorsing_dijatuhkan(): void
    {
        $this->diskorsi('Budi', '2026-11-30', '2026-12-01');
        PenempatanRombel::query()->where('siswa_id', $this->siswa['Budi']->id)->update(['rombel_id' => $this->xb->id]);
        $this->rekap('Dodi', '2026-11-30', StatusPresensi::Hadir);

        $harian = app(PresensiGerbang::class)->harianPerRombel('2026-12-01');
        $lampau = app(PresensiGerbang::class)->harianPerRombel('2026-11-30');
        $perRombel = app(PresensiGerbang::class)->rekapPerRombel('2026-11-30', '2026-12-04');
        $perOrang = fn (Rombel $rombel): array => array_map(
            fn (array $baris): array => [explode(' (', $baris['nama'])[0], $baris['skorsing']],
            app(PresensiGerbang::class)->rekapPerOrang(KelompokPresensi::Siswa, '2026-11-30', '2026-12-04', $rombel->id),
        );

        $this->assertSame([[3, 1, 2], [1, 0, 1]], array_map(fn (array $baris): array => [$baris['siswa'], $baris['skorsing'], $baris['belum']], $harian));
        $this->assertSame([['X-A', 1, 1], ['X-B', 1, 0]], array_map(fn (array $baris): array => [$baris['rombel'], $baris['siswa'], $baris['skorsing']], $lampau));
        $this->assertSame([['X-A', 2], ['X-B', 0]], array_map(fn (array $baris): array => [$baris['rombel'], $baris['skorsing']], $perRombel));
        $this->assertSame([['Budi', 2]], $perOrang($this->xa));
        $this->assertSame([['Dodi', 0]], $perOrang($this->xb));
    }

    public function test_skorsing_yang_dibatalkan_tidak_dihitung_di_laporan_harian(): void
    {
        $this->diskorsi('Budi', '2026-12-01', '2026-12-01', dibatalkan: true);

        $baris = app(PresensiGerbang::class)->harianPerRombel('2026-12-01')[0];

        $this->assertSame([0, 3], [$baris['skorsing'], $baris['belum']]);
    }

    public function test_rekap_per_orang_menghitung_hari_sekolah_skorsing_dan_membuang_barisnya_dari_pembilang_dan_penyebut(): void
    {
        $this->diskorsi('Budi', '2026-11-26', '2026-12-03');
        HariLibur::factory()->create(['tanggal_mulai' => '2026-11-27', 'tanggal_selesai' => '2026-11-27']);
        $this->rekap('Budi', '2026-11-25', StatusPresensi::Hadir);
        $this->rekap('Budi', '2026-11-26', StatusPresensi::Hadir);
        $this->rekap('Budi', '2026-11-27', StatusPresensi::Sakit);
        $this->rekap('Budi', '2026-11-30', StatusPresensi::Alpa);
        $this->rekap('Ani', '2026-11-25', StatusPresensi::Hadir);
        $this->rekap('Ani', '2026-11-26', StatusPresensi::Alpa);

        $rekap = app(PresensiGerbang::class)->rekapPerOrang(KelompokPresensi::Siswa, '2026-11-25', '2026-12-04', $this->xa->id);

        $this->assertSame(
            [['Ani (NIS '.$this->siswa['Ani']->nis.')', 1, 1, 0, 50.0], ['Budi (NIS '.$this->siswa['Budi']->nis.')', 1, 0, 3, 100.0]],
            array_map(fn (array $baris): array => [$baris['nama'], $baris['hadir'], $baris['alpa'], $baris['skorsing'], $baris['persen_hadir']], $rekap),
        );
        $this->assertSame(0, $rekap[1]['sakit']);
    }

    public function test_rentang_rekap_memotong_skorsing_dan_siswa_yang_semua_harinya_diskors_tetap_muncul(): void
    {
        $this->diskorsi('Budi', '2026-11-26', '2026-12-03');
        $this->rekap('Budi', '2026-12-01', StatusPresensi::Hadir);

        $rekap = app(PresensiGerbang::class)->rekapPerOrang(KelompokPresensi::Siswa, '2026-11-30', '2026-12-04', null);

        $this->assertSame(
            [['Budi (NIS '.$this->siswa['Budi']->nis.')', 0, 2, null]],
            array_map(fn (array $baris): array => [$baris['nama'], $baris['hadir'], $baris['skorsing'], $baris['persen_hadir']], $rekap),
        );
    }

    /**
     * Penyebut 0 (semua hari siswa itu skorsing) bukan 0,0 persen: persen
     * hadirnya tidak ada (null), baik untuk baris tambahan tanpa catatan
     * maupun untuk catatan yang seluruhnya jatuh di hari skorsing; siswa
     * biasa tetap angka.
     */
    public function test_persen_hadir_null_bila_penyebut_nol_dan_angka_untuk_siswa_biasa(): void
    {
        $this->diskorsi('Budi', '2026-11-30', '2026-12-01');
        $this->diskorsi('Citra', '2026-11-30', '2026-12-01');
        $this->rekap('Citra', '2026-11-30', StatusPresensi::Hadir);
        $this->rekap('Ani', '2026-11-30', StatusPresensi::Hadir);

        $perOrang = app(PresensiGerbang::class)->rekapPerOrang(KelompokPresensi::Siswa, '2026-11-30', '2026-12-01', $this->xa->id);
        $perRombel = app(PresensiGerbang::class)->rekapPerRombel('2026-11-30', '2026-12-01');

        $this->assertSame(
            [['Ani', 100.0], ['Budi', null], ['Citra', null]],
            array_map(fn (array $baris): array => [explode(' (', $baris['nama'])[0], $baris['persen_hadir']], $perOrang),
        );
        $this->assertSame([['X-A', 100.0]], array_map(fn (array $baris): array => [$baris['rombel'], $baris['persen_hadir']], $perRombel));
    }

    public function test_persen_hadir_rombel_null_bila_semua_siswanya_diskors_sepanjang_rentang(): void
    {
        $this->diskorsi('Dodi', '2026-11-30', '2026-12-01', rombel: $this->xb);

        $perRombel = app(PresensiGerbang::class)->rekapPerRombel('2026-11-30', '2026-12-01');

        $this->assertSame([['X-B', 2, null]], array_map(fn (array $baris): array => [$baris['rombel'], $baris['skorsing'], $baris['persen_hadir']], $perRombel));
    }

    public function test_hari_sesudah_hari_ini_tidak_dihitung_dan_skorsing_dibatalkan_tidak_dihitung(): void
    {
        $this->diskorsi('Budi', '2026-12-02', '2026-12-04');
        $this->diskorsi('Citra', '2026-11-30', '2026-12-01', dibatalkan: true);
        $this->rekap('Citra', '2026-11-30', StatusPresensi::Sakit);

        $rekap = app(PresensiGerbang::class)->rekapPerOrang(KelompokPresensi::Siswa, '2026-11-30', '2026-12-04', null);

        $this->assertSame(
            [['Citra', 1, 0]],
            array_map(fn (array $baris): array => [explode(' (', $baris['nama'])[0], $baris['sakit'], $baris['skorsing']], $rekap),
        );
    }

    public function test_rekap_per_rombel_menghitung_skorsing_dan_persen_hadir_tanpa_hari_skorsing(): void
    {
        $this->diskorsi('Budi', '2026-11-26', '2026-12-03');
        HariLibur::factory()->create(['tanggal_mulai' => '2026-11-27', 'tanggal_selesai' => '2026-11-27']);
        $this->rekap('Budi', '2026-11-25', StatusPresensi::Hadir);
        $this->rekap('Budi', '2026-11-26', StatusPresensi::Hadir);
        $this->rekap('Ani', '2026-11-25', StatusPresensi::Hadir);
        $this->rekap('Citra', '2026-11-25', StatusPresensi::Sakit);
        $this->rekap('Dodi', '2026-11-25', StatusPresensi::Hadir);

        $rekap = app(PresensiGerbang::class)->rekapPerRombel('2026-11-25', '2026-12-04');

        $this->assertSame(
            [['X-A', 2, 1, 3, 66.7], ['X-B', 1, 0, 0, 100.0]],
            array_map(fn (array $baris): array => [$baris['rombel'], $baris['hadir'], $baris['sakit'], $baris['skorsing'], $baris['persen_hadir']], $rekap),
        );
    }

    public function test_hari_jeda_antarsemester_hanya_dihitung_kolom_skorsing_kalau_bukan_hari_libur(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Makassar'));
        $this->diskorsi('Budi', '2026-12-30', '2027-01-05');
        $perOrang = fn (): array => array_map(
            fn (array $baris): array => [explode(' (', $baris['nama'])[0], $baris['skorsing']],
            app(PresensiGerbang::class)->rekapPerOrang(KelompokPresensi::Siswa, '2026-12-28', '2027-01-10', $this->xa->id),
        );

        $this->assertSame([['Budi', 5]], $perOrang());

        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-31', 'tanggal_selesai' => '2027-01-03']);

        $this->assertSame([['Budi', 3]], $perOrang());
    }

    private function diskorsi(string $nama, string $mulai, string $selesai, bool $dibatalkan = false, ?Rombel $rombel = null): SkorsingSiswa
    {
        $pabrik = $dibatalkan ? SkorsingSiswa::factory()->dibatalkan() : SkorsingSiswa::factory();

        return $pabrik->create(['siswa_id' => $this->siswa[$nama]->id, 'rombel_id' => ($rombel ?? $this->xa)->id, 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);
    }

    private function rekap(string $nama, string $tanggal, StatusPresensi $status): void
    {
        $siswa = $this->siswa[$nama];

        PresensiHarian::factory()->create([
            'siswa_id' => $siswa->id,
            'tanggal' => $tanggal,
            'status' => $status,
            'jam_masuk' => null,
            'menit_terlambat' => null,
            'rombel_id' => PenempatanRombel::query()->where('siswa_id', $siswa->id)->value('rombel_id'),
        ]);
    }
}
