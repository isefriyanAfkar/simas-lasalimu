<?php

namespace Tests\Feature\Filament\Widgets;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Peringatan di dasbor admin: semester aktif belum punya guru BK. Tampil
 * hanya untuk operator dan super_admin.
 */
class PeringatanGuruBkTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TEKS = 'Semester aktif belum punya guru BK. Tugaskan mata pelajaran berlayanan BK di Penugasan Mengajar supaya pelanggaran dan tindak lanjut poin bisa dicatat.';

    private Semester $ganjil;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_the_warning_shows_for_an_operator_when_the_active_semester_has_no_bk_teacher(): void
    {
        $this->aktifkanSemester();

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSeeText(self::TEKS);
    }

    public function test_the_warning_shows_for_a_super_admin(): void
    {
        $this->aktifkanSemester();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSeeText(self::TEKS);
    }

    public function test_the_warning_is_hidden_when_a_bk_teacher_exists(): void
    {
        $this->aktifkanSemester();
        $this->tugaskanGuruBk();

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS);
    }

    public function test_the_warning_is_hidden_without_an_active_semester(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS);
    }

    public function test_the_warning_is_hidden_for_a_petugas_presensi(): void
    {
        $this->aktifkanSemester();
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        $this->actingAs($petugas)
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS);
    }

    public function test_a_device_account_cannot_open_the_dashboard_at_all(): void
    {
        $this->aktifkanSemester();
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);

        $this->actingAs($perangkat)
            ->get('/admin')
            ->assertForbidden();
    }

    private function aktifkanSemester(): void
    {
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
    }

    private function tugaskanGuruBk(): void
    {
        $mapel = MataPelajaran::factory()->create(['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'layanan' => LayananMapel::Bk]);
        $rombel = Rombel::factory()->for($this->ganjil->tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);

        PenugasanMengajar::factory()->create([
            'semester_id' => $this->ganjil->id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => Ptk::factory()->create()->id,
            'jp' => 2,
        ]);
    }
}
