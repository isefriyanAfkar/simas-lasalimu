<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Filament\Resources\PenugasanMengajars\Pages\ListPenugasanMengajars;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * "Salin dari semester sebelumnya": the running assignments of the semester
 * just before the target are copied into it, for the rombel of the same
 * name in the target's school year. Existing ones are skipped, teachers who
 * are no longer active are reported. A summary comes first; saving is all
 * or nothing, and refuses when the data changed since the summary. Today is
 * 26 November 2026, inside Ganjil 2026/2027.
 */
class SalinPenugasanMengajarTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private Semester $genapLalu;

    private Semester $ganjil;

    private Semester $genap;

    private MataPelajaran $matematika;

    private MataPelajaran $fisika;

    private Ptk $hafida;

    private Ptk $darto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $this->operator = User::factory()->operator()->create();

        $service = app(TahunAjaranService::class);
        $lalu = $service->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27']);
        $aktif = $service->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $service->activate(User::factory()->superAdmin()->create(), $aktif);
        $this->genapLalu = $lalu->semester()->where('jenis', 'genap')->sole();
        $this->ganjil = $aktif->semester()->where('jenis', 'ganjil')->sole();
        $this->genap = $aktif->semester()->where('jenis', 'genap')->sole();

        $this->matematika = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $this->fisika = MataPelajaran::factory()->create(['kode' => 'FIS', 'nama' => 'Fisika']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        $this->darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
    }

    public function test_from_ganjil_to_genap_the_running_assignments_are_copied_into_the_same_rombel(): void
    {
        $xa = $this->rombel($this->ganjil->tahunAjaran, 'A');
        $this->penugasan($this->ganjil, $xa, $this->matematika, $this->hafida, 4);
        $this->penugasan($this->ganjil, $xa, $this->fisika, $this->darto, 3);
        $this->penugasan($this->ganjil, $xa, $this->fisika, $this->hafida, 2, berakhir: true);

        $pratinjau = $this->service()->pratinjauSalin($this->genap);

        $this->assertSame('Ganjil 2026/2027', $pratinjau['sumber']);
        $this->assertSame(['X-A MTK Matematika: Hafida (4 JP)', 'X-A FIS Fisika: Darto (3 JP)'], array_column($pratinjau['disalin'], 'label'));
        $this->assertSame([[], [], []], [$pratinjau['sudah_ada'], $pratinjau['rombel_tidak_ada'], $pratinjau['guru_tidak_aktif']]);

        $jumlah = $this->service()->salin($this->operator, $this->genap, $pratinjau['sidik']);

        $this->assertSame(2, $jumlah);
        $this->assertSame(
            [[$xa->id, $this->matematika->id, $this->hafida->id, 4], [$xa->id, $this->fisika->id, $this->darto->id, 3]],
            PenugasanMengajar::query()->where('semester_id', $this->genap->id)->orderBy('id')->get()
                ->map(fn (PenugasanMengajar $p): array => [$p->rombel_id, $p->mata_pelajaran_id, $p->ptk_id, $p->jp])->all(),
        );
        $log = Activity::query()->where('event', 'penugasan_mengajar_disalin')->sole();
        $this->assertTrue($log->causer->is($this->operator));
        $this->assertSame(['dari' => 'Ganjil 2026/2027', 'ke' => 'Genap 2026/2027', 'jumlah' => 2], $log->attribute_changes['attributes']);
    }

    public function test_into_a_new_school_year_the_rombel_is_matched_by_name_and_the_rest_is_reported(): void
    {
        $xaLalu = $this->rombel($this->genapLalu->tahunAjaran, 'A');
        $xbLalu = $this->rombel($this->genapLalu->tahunAjaran, 'B');
        $xcLalu = $this->rombel($this->genapLalu->tahunAjaran, 'C');
        $xa = $this->rombel($this->ganjil->tahunAjaran, 'A');
        $xc = $this->rombel($this->ganjil->tahunAjaran, 'C');
        $pensiun = Ptk::factory()->for(User::factory()->state(['name' => 'Sarni']))->create(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-06-30']);

        $this->penugasan($this->genapLalu, $xaLalu, $this->matematika, $this->hafida, 4);
        $this->penugasan($this->genapLalu, $xbLalu, $this->matematika, $this->darto, 4);
        $this->penugasan($this->genapLalu, $xcLalu, $this->matematika, $pensiun, 4);
        $this->penugasan($this->genapLalu, $xcLalu, $this->fisika, $this->darto, 3);
        $this->penugasan($this->ganjil, $xc, $this->fisika, $this->darto, 2);

        $pratinjau = $this->service()->pratinjauSalin($this->ganjil);

        $this->assertSame('Genap 2025/2026', $pratinjau['sumber']);
        $this->assertSame(['X-A MTK Matematika: Hafida (4 JP)'], array_column($pratinjau['disalin'], 'label'));
        $this->assertSame(['X-C FIS Fisika: Darto (3 JP)'], array_column($pratinjau['sudah_ada'], 'label'));
        $this->assertSame(['X-B MTK Matematika: Darto (4 JP)'], array_column($pratinjau['rombel_tidak_ada'], 'label'));
        $this->assertSame(['X-C MTK Matematika: Sarni (4 JP)'], array_column($pratinjau['guru_tidak_aktif'], 'label'));

        $this->assertSame(1, $this->service()->salin($this->operator, $this->ganjil, $pratinjau['sidik']));
        $this->assertSame(1, PenugasanMengajar::query()->where('semester_id', $this->ganjil->id)->where('rombel_id', $xa->id)->count());
    }

    public function test_nothing_is_copied_when_the_data_changed_after_the_summary(): void
    {
        $xa = $this->rombel($this->ganjil->tahunAjaran, 'A');
        $this->penugasan($this->ganjil, $xa, $this->matematika, $this->hafida, 4);
        $pratinjau = $this->service()->pratinjauSalin($this->genap);
        $this->penugasan($this->ganjil, $xa, $this->fisika, $this->darto, 3);

        try {
            $this->service()->salin($this->operator, $this->genap, $pratinjau['sidik']);
            $this->fail('A copy that differs from its summary was saved.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Data penugasan berubah sejak ringkasan dibuat, jadi tidak ada yang disalin. Periksa ringkasan yang baru, lalu salin lagi.', $exception->getMessage());
        }

        $this->assertSame(0, PenugasanMengajar::query()->where('semester_id', $this->genap->id)->count());
    }

    public function test_a_copy_that_fails_halfway_leaves_nothing(): void
    {
        $xa = $this->rombel($this->ganjil->tahunAjaran, 'A');
        $this->penugasan($this->ganjil, $xa, $this->matematika, $this->hafida, 4);
        $this->penugasan($this->ganjil, $xa, $this->fisika, $this->darto, 3);
        $pratinjau = $this->service()->pratinjauSalin($this->genap);
        $dibuat = 0;
        PenugasanMengajar::created(function () use (&$dibuat): void {
            if (++$dibuat === 2) {
                throw new RuntimeException('Server mati.');
            }
        });

        try {
            $this->service()->salin($this->operator, $this->genap, $pratinjau['sidik']);
            $this->fail('The copy did not stop.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Server mati.', $exception->getMessage());
        }

        $this->assertSame(0, PenugasanMengajar::query()->where('semester_id', $this->genap->id)->count());
    }

    public function test_an_earlier_semester_cannot_be_the_target(): void
    {
        try {
            $this->service()->pratinjauSalin($this->genapLalu);
            $this->fail('An earlier semester was offered as a target.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Semester Genap 2025/2026 sudah lewat. Penugasannya hanya bisa dilihat.', $exception->getMessage());
        }
    }

    public function test_without_an_earlier_semester_there_is_nothing_to_copy(): void
    {
        Semester::query()->where('tahun_ajaran_id', $this->genapLalu->tahun_ajaran_id)->delete();
        TahunAjaran::query()->whereKey($this->genapLalu->tahun_ajaran_id)->delete();

        $pratinjau = $this->service()->pratinjauSalin($this->ganjil);

        $this->assertNull($pratinjau['sumber']);
        $this->assertSame([], $pratinjau['disalin']);

        try {
            $this->service()->salin($this->operator, $this->ganjil, $pratinjau['sidik']);
            $this->fail('An empty copy was saved.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Tidak ada penugasan yang bisa disalin ke semester Ganjil 2026/2027.', $exception->getMessage());
        }
    }

    public function test_operator_copies_from_the_list_after_seeing_the_summary(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->operator);
        $xa = $this->rombel($this->ganjil->tahunAjaran, 'A');
        $this->penugasan($this->ganjil, $xa, $this->matematika, $this->hafida, 4);

        $ringkasan = (string) ListPenugasanMengajars::ringkasan($this->genap->id);
        $this->assertStringContainsString('Dari semester Ganjil 2026/2027.', $ringkasan);
        $this->assertStringContainsString('Disalin (1)', $ringkasan);
        $this->assertStringContainsString('<li>X-A MTK Matematika: Hafida (4 JP)</li>', $ringkasan);

        Livewire::test(ListPenugasanMengajars::class)
            ->mountAction('salin')
            ->fillForm(['semester_id' => $this->genap->id])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(1, PenugasanMengajar::query()->where('semester_id', $this->genap->id)->count());
    }

    private function penugasan(Semester $semester, Rombel $rombel, MataPelajaran $mapel, Ptk $ptk, int $jp, bool $berakhir = false): PenugasanMengajar
    {
        return PenugasanMengajar::factory()->create([
            'semester_id' => $semester->id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => $jp,
            'tanggal_selesai' => $berakhir ? $semester->tanggal_mulai->addMonth()->toDateString() : null,
            'catatan_selesai' => $berakhir ? 'Mutasi' : null,
        ]);
    }

    private function rombel(TahunAjaran $tahunAjaran, string $penanda): Rombel
    {
        return Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => $penanda]);
    }

    private function service(): PenugasanMengajarService
    {
        return app(PenugasanMengajarService::class);
    }
}
