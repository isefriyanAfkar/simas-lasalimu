<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PeriodeAkademik;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * PeriodeAkademik::semesterAktifSegeraBerakhir: semester aktif yang berakhir
 * dalam 14 hari atau kurang dan belum punya semester sesudahnya.
 * Semester Ganjil aktif berakhir 2026-12-18.
 */
class SemesterAktifSegeraBerakhirTest extends TestCase
{
    use LazilyRefreshDatabase;

    private TahunAjaran $tahunAjaran;

    private Semester $ganjil;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        $this->ganjil = Semester::factory()->for($this->tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2026-12-18', 'status_aktif' => true]);
    }

    public function test_empat_belas_hari_sebelum_berakhir_tampil(): void
    {
        $this->travelTo('2026-12-04 09:00:00');

        $this->assertSame($this->ganjil->id, app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir()?->id);
    }

    public function test_lima_belas_hari_sebelum_berakhir_tidak_tampil(): void
    {
        $this->travelTo('2026-12-03 09:00:00');

        $this->assertNull(app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir());
    }

    public function test_hari_terakhir_semester_tampil(): void
    {
        $this->travelTo('2026-12-18 09:00:00');

        $this->assertNotNull(app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir());
    }

    public function test_semester_aktif_yang_sudah_lewat_tanggal_selesainya_tampil(): void
    {
        $this->travelTo('2026-12-25 09:00:00');

        $this->assertNotNull(app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir());
    }

    public function test_tidak_tampil_kalau_sudah_ada_semester_sesudahnya(): void
    {
        Semester::factory()->for($this->tahunAjaran)->genap()->create(['tanggal_mulai' => '2027-01-04', 'tanggal_selesai' => '2027-06-26']);
        $this->travelTo('2026-12-15 09:00:00');

        $this->assertNull(app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir());
    }

    public function test_semester_yang_dimulai_di_hari_selesai_semester_aktif_belum_dianggap_sesudahnya(): void
    {
        Semester::factory()->for($this->tahunAjaran)->genap()->create(['tanggal_mulai' => '2026-12-18', 'tanggal_selesai' => '2027-06-26']);
        $this->travelTo('2026-12-15 09:00:00');

        $this->assertNotNull(app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir());
    }

    public function test_tidak_tampil_tanpa_semester_aktif(): void
    {
        $this->ganjil->update(['status_aktif' => false]);
        $this->travelTo('2026-12-15 09:00:00');

        $this->assertNull(app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir());
    }

    public function test_batas_hari_bisa_diatur(): void
    {
        $this->travelTo('2026-12-01 09:00:00');

        $this->assertNull(app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir());
        $this->assertNotNull(app(PeriodeAkademik::class)->semesterAktifSegeraBerakhir(30));
    }
}
