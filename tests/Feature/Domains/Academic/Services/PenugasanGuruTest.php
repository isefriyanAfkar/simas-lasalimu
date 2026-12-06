<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * PenugasanGuru: the one standard way to read a teacher's assignments and
 * groups in the active semester, the members of a group, and the teaching
 * load per semester. Today is 26 November 2026, inside Ganjil 2026/2027.
 */
class PenugasanGuruTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Semester $ganjil;

    private Semester $genap;

    private Rombel $xa;

    private Rombel $xb;

    private Ptk $hafida;

    private Ptk $darto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->genap = $tahunAjaran->semester()->where('jenis', 'genap')->sole();
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->xb = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'B']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['sertifikasi' => true, 'tahun_sertifikasi' => 2015]);
        $this->darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
    }

    public function test_a_teachers_running_assignments_in_the_active_semester(): void
    {
        $mtk = $this->penugasan($this->ganjil, $this->xb, 'MTK', $this->hafida, 4);
        $fis = $this->penugasan($this->ganjil, $this->xa, 'FIS', $this->hafida, 3);
        $this->penugasan($this->ganjil, $this->xa, 'KIM', $this->hafida, 2, berakhir: '2026-10-01');
        $this->penugasan($this->genap, $this->xa, 'BIN', $this->hafida, 4);
        $this->penugasan($this->ganjil, $this->xa, 'ING', $this->darto, 4);
        $nanti = $this->penugasan($this->ganjil, $this->xa, 'EKO', $this->hafida, 2, berakhir: '2026-12-15');

        $hasil = $this->service()->penugasanSemesterAktif($this->hafida);

        $this->assertSame([$nanti->id, $fis->id, $mtk->id], $hasil->pluck('id')->all());
        $this->assertTrue($hasil->first()->relationLoaded('rombel'));
        $this->assertTrue($hasil->first()->relationLoaded('mataPelajaran'));
    }

    public function test_nothing_is_read_without_an_active_semester(): void
    {
        $this->penugasan($this->ganjil, $this->xa, 'MTK', $this->hafida, 4);
        Semester::query()->update(['status_aktif' => false]);

        $this->assertSame([], $this->service()->penugasanSemesterAktif($this->hafida)->all());
        $this->assertSame([], $this->service()->kelompokSemesterAktif($this->hafida)->all());
    }

    public function test_a_teachers_groups_in_the_active_semester_and_their_members(): void
    {
        $bio = $this->kelompok($this->ganjil, 'BIO 1', $this->hafida, 4);
        $this->kelompok($this->genap, 'BIO 2', $this->hafida, 4);
        $this->kelompok($this->ganjil, 'KIM 1', $this->darto, 4);
        $citra = $this->anggota($bio, 'Citra');
        $budi = $this->anggota($bio, 'Budi');
        $budi->update(['status' => StatusSiswa::Keluar, 'tanggal_keluar' => '2026-11-01']);

        $this->assertSame([$bio->id], $this->service()->kelompokSemesterAktif($this->hafida)->pluck('id')->all());
        $this->assertSame([$budi->id, $citra->id], $this->service()->anggotaKelompok($bio)->pluck('id')->all());
    }

    public function test_the_teaching_load_adds_running_assignments_and_groups_and_flags_certified_teachers_below_24_jp(): void
    {
        $this->penugasan($this->ganjil, $this->xa, 'MTK', $this->hafida, 12);
        $this->penugasan($this->ganjil, $this->xb, 'MTK', $this->hafida, 6, berakhir: '2026-10-01');
        $this->kelompok($this->ganjil, 'BIO 1', $this->hafida, 4);
        $this->penugasan($this->ganjil, $this->xa, 'FIS', $this->darto, 20);
        $this->penugasan($this->genap, $this->xa, 'MTK', $this->hafida, 30);
        $eka = Ptk::factory()->for(User::factory()->state(['name' => 'Eka']))->create(['sertifikasi' => true, 'tahun_sertifikasi' => 2018]);
        $this->penugasan($this->ganjil, $this->xb, 'BIN', $eka, 24);
        Ptk::factory()->tendik()->create();

        $beban = $this->service()->bebanMengajar($this->ganjil)->keyBy(fn (array $baris): string => $baris['ptk']->user->name);

        $this->assertSame(['Darto', 'Eka', 'Hafida'], $beban->keys()->all());
        $this->assertSame([12, 4, 16, true], [$beban['Hafida']['jp_penugasan'], $beban['Hafida']['jp_kelompok'], $beban['Hafida']['total'], $beban['Hafida']['di_bawah_24']]);
        $this->assertSame([20, 0, 20, false], [$beban['Darto']['jp_penugasan'], $beban['Darto']['jp_kelompok'], $beban['Darto']['total'], $beban['Darto']['di_bawah_24']]);
        $this->assertSame([24, false], [$beban['Eka']['total'], $beban['Eka']['di_bawah_24']]);
    }

    public function test_the_load_of_an_earlier_semester_is_counted_at_its_end_not_today(): void
    {
        $lalu = app(TahunAjaranService::class)->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27']);
        $genapLalu = $lalu->semester()->where('jenis', 'genap')->sole();
        $xaLalu = Rombel::factory()->for($lalu)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->penugasan($genapLalu, $xaLalu, 'MTK', $this->hafida, 10, berakhir: $genapLalu->tanggal_selesai->toDateString());
        $this->penugasan($genapLalu, $xaLalu, 'FIS', $this->hafida, 6);
        $this->penugasan($genapLalu, $xaLalu, 'KIM', $this->hafida, 4, berakhir: '2026-03-01');

        $beban = $this->service()->bebanMengajar($genapLalu)->keyBy(fn (array $baris): string => $baris['ptk']->user->name);

        $this->assertSame(16, $beban['Hafida']['jp_penugasan']);
    }

    /**
     * Senin 7 Desember pukul 06.00 WITA masih Minggu 6 Desember menurut UTC.
     * Penugasan yang selesai 6 Desember sudah berakhir pada hari sekolah itu,
     * jadi tidak berjalan.
     */
    public function test_running_assignments_read_today_through_the_school_clock(): void
    {
        $berjalan = $this->penugasan($this->ganjil, $this->xa, 'MTK', $this->hafida, 4);
        $this->penugasan($this->ganjil, $this->xb, 'MTK', $this->hafida, 6, berakhir: '2026-12-06');

        $aktif = $this->diJamSekolahWita('2026-12-07 06:00:00', fn (): array => $this->service()->penugasanSemesterAktif($this->hafida)->pluck('id')->all());

        $this->assertSame([$berjalan->id], $aktif);
    }

    /**
     * Sama seperti di atas: beban mengajar hari itu tidak menghitung
     * penugasan yang selesai 6 Desember.
     */
    public function test_the_load_reads_today_through_the_school_clock(): void
    {
        $this->penugasan($this->ganjil, $this->xa, 'MTK', $this->hafida, 4);
        $this->penugasan($this->ganjil, $this->xb, 'MTK', $this->hafida, 6, berakhir: '2026-12-06');

        $beban = $this->diJamSekolahWita('2026-12-07 06:00:00', fn (): int => $this->service()->bebanMengajar($this->ganjil)->firstWhere(fn (array $baris): bool => $baris['ptk']->is($this->hafida))['jp_penugasan']);

        $this->assertSame(4, $beban);
    }

    /**
     * Sama seperti di atas: penugasan yang selesai 6 Desember sudahBerakhir().
     */
    public function test_an_assignment_has_ended_by_the_school_clock(): void
    {
        $selesai = $this->penugasan($this->ganjil, $this->xb, 'MTK', $this->hafida, 6, berakhir: '2026-12-06');

        $this->assertTrue($this->diJamSekolahWita('2026-12-07 06:00:00', fn (): bool => $selesai->fresh()->sudahBerakhir()));
    }

    private function penugasan(Semester $semester, Rombel $rombel, string $kode, Ptk $ptk, int $jp, ?string $berakhir = null): PenugasanMengajar
    {
        $mapel = MataPelajaran::query()->firstWhere('kode', $kode) ?? MataPelajaran::factory()->create(['kode' => $kode, 'nama' => "Mapel {$kode}"]);

        return PenugasanMengajar::factory()->create([
            'semester_id' => $semester->id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => $jp,
            'tanggal_selesai' => $berakhir,
            'catatan_selesai' => $berakhir === null ? null : 'Mutasi',
        ]);
    }

    private function kelompok(Semester $semester, string $nama, Ptk $ptk, int $jp): KelompokMapelPilihan
    {
        return KelompokMapelPilihan::factory()->create(['semester_id' => $semester->id, 'nama' => $nama, 'ptk_id' => $ptk->id, 'jp' => $jp]);
    }

    private function anggota(KelompokMapelPilihan $kelompok, string $nama): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        AnggotaKelompokMapelPilihan::factory()->create(['kelompok_id' => $kelompok->id, 'siswa_id' => $siswa->id]);

        return $siswa;
    }

    private function service(): PenugasanGuru
    {
        return app(PenugasanGuru::class);
    }
}
