<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Penutupan presensi gerbang dan skorsing: siswa yang diskors pada hari itu
 * tidak mendapat alpa otomatis dan tidak ada status baru di presensi_harian.
 * 2026-12-01 hari Selasa, hari ditutup pukul 17.00 (WITA), presensi berlaku
 * sejak 2026-12-01. Budi diskors, Ani dan Citra tidak.
 */
class SkorsingPenutupanGerbangTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Rombel $xa;

    private Siswa $budi;

    private Siswa $ani;

    private Siswa $citra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 10:00:00', 'Asia/Makassar'));
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = $this->siswa('Budi');
        $this->ani = $this->siswa('Ani');
        $this->citra = $this->siswa('Citra');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_siswa_yang_diskors_tanpa_catatan_tidak_mendapat_alpa_dan_siswa_lain_tetap_alpa(): void
    {
        $this->diskorsi($this->budi, '2026-12-01', '2026-12-01');
        $kejadian = [];
        Event::listen(PresensiTercatat::class, function (PresensiTercatat $event) use (&$kejadian): void {
            $kejadian[] = [$event->presensiHarianId, $event->jenis];
        });

        $hasil = $this->tutup('2026-12-01 17:01:00');

        $alpa = PresensiHarian::query()->where('status', StatusPresensi::Alpa->value)->orderBy('siswa_id')->get();
        $this->assertSame([$this->ani->id, $this->citra->id], $alpa->pluck('siswa_id')->sort()->values()->all());
        $this->assertSame(0, PresensiHarian::query()->where('siswa_id', $this->budi->id)->count());
        $this->assertSame(array_map(fn (PresensiHarian $baris): array => [$baris->id, JenisKejadianPresensi::Alpa], $alpa->all()), $kejadian);
        $this->assertSame(2, $hasil[0]['alpa']);
    }

    public function test_skorsing_tanggal_depan_berlaku_saat_hari_itu_tiba(): void
    {
        $this->diskorsi($this->budi, '2026-12-02', '2026-12-02');

        $hasil = $this->tutup('2026-12-02 17:01:00');

        $this->assertSame(['2026-12-01', '2026-12-02'], array_column($hasil, 'tanggal'));
        $this->assertSame([3, 2], array_column($hasil, 'alpa'));
        $this->assertSame(
            ['2026-12-01'],
            PresensiHarian::query()->where('siswa_id', $this->budi->id)->get()->map(fn (PresensiHarian $baris): string => $baris->tanggal->toDateString())->all(),
        );
    }

    public function test_skorsing_yang_dibatalkan_tidak_menahan_alpa(): void
    {
        SkorsingSiswa::factory()->dibatalkan()->create(['siswa_id' => $this->budi->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01']);

        $this->tutup('2026-12-01 17:01:00');

        $this->assertSame(StatusPresensi::Alpa, PresensiHarian::query()->where('siswa_id', $this->budi->id)->sole()->status);
    }

    /**
     * Cakupan perilaku yang sudah benar: PresensiGerbangService tidak
     * diubah, jadi siswa yang diskors dan tap di kios tetap Hadir.
     */
    public function test_siswa_yang_diskors_dan_tap_di_kios_tercatat_hadir_apa_adanya(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $this->budi->id]);
        $this->diskorsi($this->budi, '2026-12-01', '2026-12-01');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 07:00:00', 'Asia/Makassar'));

        $hasil = app(PresensiGerbangService::class)->pindai($perangkat, '0012345678');

        $this->assertTrue($hasil->diterima);
        $this->assertSame(StatusPresensi::Hadir, PresensiHarian::query()->where('siswa_id', $this->budi->id)->sole()->status);
    }

    private function diskorsi(Siswa $siswa, string $mulai, string $selesai): SkorsingSiswa
    {
        return SkorsingSiswa::factory()->create(['siswa_id' => $siswa->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);
    }

    /**
     * @return list<array{tanggal: string, kelompok: string, hari_sekolah: bool, alpa: int, tanpa_pulang: int}>
     */
    private function tutup(string $waktu): array
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($waktu, 'Asia/Makassar'));

        return array_values(array_filter(
            app(PenutupanPresensiService::class)->jalankan(),
            fn (array $hari): bool => $hari['kelompok'] === 'siswa',
        ));
    }

    private function siswa(string $nama): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        PenempatanRombel::factory()->for($siswa)->for($this->xa)->create();

        return $siswa;
    }
}
