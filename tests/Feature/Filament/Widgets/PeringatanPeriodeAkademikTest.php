<?php

namespace Tests\Feature\Filament\Widgets;

use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Peringatan di dasbor admin: semester aktif segera berakhir tanpa semester
 * berikutnya, atau hari ini hari kerja tanpa semester. Tampil hanya untuk
 * operator dan super_admin. Ganjil aktif 2026-07-13 sampai 2026-12-18;
 * Genap 2027-01-04 sampai 2027-06-26 (kalau dibuat).
 */
class PeringatanPeriodeAkademikTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TEKS_SEGERA_BERAKHIR = 'Semester aktif berakhir pada';

    private const string TEKS_TANPA_SEMESTER = 'Hari ini hari kerja, tetapi tidak masuk semester mana pun';

    private TahunAjaran $tahunAjaran;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');

        $this->tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($this->tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2026-12-18', 'status_aktif' => true]);
    }

    public function test_peringatan_semester_segera_berakhir_tampil_untuk_operator(): void
    {
        $this->travelTo('2026-12-10 09:00:00');

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSeeText(self::TEKS_SEGERA_BERAKHIR)
            ->assertSeeText('18-12-2026')
            ->assertDontSeeText(self::TEKS_TANPA_SEMESTER);
    }

    public function test_peringatan_hari_kerja_tanpa_semester_tampil_untuk_super_admin(): void
    {
        $this->travelTo('2026-12-22 09:00:00');

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSeeText(self::TEKS_TANPA_SEMESTER);
    }

    public function test_keadaan_normal_tidak_menampilkan_peringatan(): void
    {
        $this->travelTo('2026-10-14 09:00:00');

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS_SEGERA_BERAKHIR)
            ->assertDontSeeText(self::TEKS_TANPA_SEMESTER);
    }

    public function test_sudah_ada_semester_berikutnya_dan_hari_ini_dalam_semester_tidak_menampilkan_peringatan(): void
    {
        Semester::factory()->for($this->tahunAjaran)->genap()->create(['tanggal_mulai' => '2027-01-04', 'tanggal_selesai' => '2027-06-26']);
        $this->travelTo('2026-12-15 09:00:00');

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS_SEGERA_BERAKHIR)
            ->assertDontSeeText(self::TEKS_TANPA_SEMESTER);
    }

    public function test_hari_libur_atau_akhir_pekan_di_jeda_tidak_menampilkan_peringatan_hari_kerja(): void
    {
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-22', 'tanggal_selesai' => '2026-12-22', 'kelompok' => null]);
        $this->travelTo('2026-12-22 09:00:00');

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS_TANPA_SEMESTER);

        $this->travelTo('2026-12-20 09:00:00');

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS_TANPA_SEMESTER);
    }

    public function test_peringatan_tersembunyi_untuk_petugas_presensi(): void
    {
        $this->travelTo('2026-12-22 09:00:00');
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        $this->actingAs($petugas)
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS_TANPA_SEMESTER)
            ->assertDontSeeText(self::TEKS_SEGERA_BERAKHIR);
    }
}
