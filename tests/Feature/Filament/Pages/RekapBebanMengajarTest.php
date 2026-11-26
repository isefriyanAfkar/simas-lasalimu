<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Filament\Pages\RekapBebanMengajar;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Rekap Beban Mengajar: per teacher, for the chosen semester (the active one
 * by default), the JP of running assignments and of groups, and a flag for
 * certified teachers below 24 JP. Read only.
 */
class RekapBebanMengajarTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Semester $ganjil;

    private Semester $genap;

    private Ptk $hafida;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->genap = $tahunAjaran->semester()->where('jenis', 'genap')->sole();
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['sertifikasi' => true, 'tahun_sertifikasi' => 2015]);
        $xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        PenugasanMengajar::factory()->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $xa->id, 'ptk_id' => $this->hafida->id, 'jp' => 12]);
        KelompokMapelPilihan::factory()->create(['semester_id' => $this->ganjil->id, 'ptk_id' => $this->hafida->id, 'jp' => 4]);
        PenugasanMengajar::factory()->create(['semester_id' => $this->genap->id, 'rombel_id' => $xa->id, 'ptk_id' => $this->hafida->id, 'jp' => 24]);
    }

    public function test_operator_opens_the_page_and_a_user_without_role_cannot(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get(RekapBebanMengajar::getUrl())
            ->assertOk()
            ->assertSee('Rekap Beban Mengajar');

        $this->actingAs(User::factory()->create())
            ->get(RekapBebanMengajar::getUrl())
            ->assertForbidden();
    }

    public function test_the_active_semester_shows_the_jp_and_flags_a_certified_teacher_below_24(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(RekapBebanMengajar::class)
            ->assertCanSeeTableRecords([$this->hafida])
            ->assertTableColumnStateSet('jp_penugasan', 12, $this->hafida)
            ->assertTableColumnStateSet('jp_kelompok', 4, $this->hafida)
            ->assertTableColumnStateSet('total', 16, $this->hafida)
            ->assertTableColumnStateSet('keterangan', 'Di bawah 24 JP', $this->hafida);
    }

    public function test_another_semester_can_be_chosen(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(RekapBebanMengajar::class)
            ->filterTable('semester_id', $this->genap->id)
            ->assertTableColumnStateSet('total', 24, $this->hafida)
            ->assertTableColumnStateSet('keterangan', null, $this->hafida);
    }
}
