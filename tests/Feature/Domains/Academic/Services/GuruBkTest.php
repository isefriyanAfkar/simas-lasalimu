<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * PenugasanGuru::adalahGuruBk dan guruBkSemesterAktif: satu-satunya sumber
 * "siapa guru BK", yaitu penugasan berjalan di semester aktif dengan mata
 * pelajaran berlayanan BK. Hari ini 26 November 2026, di dalam Ganjil
 * 2026/2027.
 */
class GuruBkTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Semester $ganjil;

    private Semester $genap;

    private Rombel $xa;

    private Ptk $hafida;

    private Ptk $darto;

    private Ptk $rudi;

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
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        $this->darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
        $this->rudi = Ptk::factory()->for(User::factory()->state(['name' => 'Rudi']))->create();
    }

    public function test_a_teacher_with_a_bk_subject_in_the_active_semester_is_a_bk_teacher(): void
    {
        $this->penugasan($this->ganjil, 'BK', $this->hafida, bk: true);

        $this->assertTrue($this->service()->adalahGuruBk($this->hafida));
    }

    public function test_a_teacher_with_only_other_subjects_is_not_a_bk_teacher(): void
    {
        $this->penugasan($this->ganjil, 'MTK', $this->hafida);

        $this->assertFalse($this->service()->adalahGuruBk($this->hafida));
        $this->assertFalse($this->service()->adalahGuruBk($this->darto));
    }

    public function test_a_bk_assignment_only_in_an_inactive_semester_does_not_count(): void
    {
        $this->penugasan($this->genap, 'BK', $this->hafida, bk: true);

        $this->assertFalse($this->service()->adalahGuruBk($this->hafida));
        $this->assertSame([], $this->service()->guruBkSemesterAktif()->all());
    }

    /**
     * Mengikuti penugasanSemesterAktif: penugasan yang sudah berakhir
     * sebelum hari ini tidak dihitung, yang berakhir hari ini atau nanti
     * masih dihitung.
     */
    public function test_an_ended_bk_assignment_no_longer_counts_but_one_ending_later_does(): void
    {
        $this->penugasan($this->ganjil, 'BK', $this->hafida, bk: true, berakhir: '2026-10-01');
        $this->penugasan($this->ganjil, 'BK', $this->darto, bk: true, berakhir: '2026-12-15');

        $this->assertFalse($this->service()->adalahGuruBk($this->hafida));
        $this->assertTrue($this->service()->adalahGuruBk($this->darto));
        $this->assertSame([$this->darto->id], $this->service()->guruBkSemesterAktif()->modelKeys());
    }

    public function test_the_bk_teachers_of_the_active_semester_are_unique_and_ordered_by_name(): void
    {
        $this->penugasan($this->ganjil, 'BK', $this->hafida, bk: true);
        $this->penugasan($this->ganjil, 'BK', $this->darto, bk: true);
        $this->penugasan($this->ganjil, 'MTK', $this->rudi);
        $xb = Rombel::factory()->for($this->xa->tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'B']);
        $this->penugasan($this->ganjil, 'BK', $this->darto, bk: true, rombel: $xb);

        $hasil = $this->service()->guruBkSemesterAktif();

        $this->assertSame([$this->darto->id, $this->hafida->id], $hasil->modelKeys());
        $this->assertContainsOnlyInstancesOf(Ptk::class, $hasil);
    }

    public function test_no_bk_teacher_is_listed_without_an_active_semester(): void
    {
        $this->penugasan($this->ganjil, 'BK', $this->hafida, bk: true);
        Semester::query()->update(['status_aktif' => false]);

        $this->assertSame([], $this->service()->guruBkSemesterAktif()->all());
        $this->assertFalse($this->service()->adalahGuruBk($this->hafida));
    }

    private function penugasan(Semester $semester, string $kode, Ptk $ptk, bool $bk = false, ?string $berakhir = null, ?Rombel $rombel = null): PenugasanMengajar
    {
        $mapel = MataPelajaran::query()->firstWhere('kode', $kode) ?? MataPelajaran::factory()->create([
            'kode' => $kode,
            'nama' => "Mapel {$kode}",
            'layanan' => $bk ? LayananMapel::Bk : null,
        ]);

        return PenugasanMengajar::factory()->create([
            'semester_id' => $semester->id,
            'rombel_id' => ($rombel ?? $this->xa)->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => 2,
            'tanggal_selesai' => $berakhir,
            'catatan_selesai' => $berakhir === null ? null : 'Mutasi',
        ]);
    }

    private function service(): PenugasanGuru
    {
        return app(PenugasanGuru::class);
    }
}
