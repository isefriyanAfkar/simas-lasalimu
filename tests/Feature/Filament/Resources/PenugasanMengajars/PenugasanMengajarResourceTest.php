<?php

namespace Tests\Feature\Filament\Resources\PenugasanMengajars;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\MataPelajaranService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Services\PtkService;
use App\Filament\Resources\PenugasanMengajars\Pages\CreatePenugasanMengajar;
use App\Filament\Resources\PenugasanMengajars\Pages\ListPenugasanMengajars;
use App\Filament\Resources\PenugasanMengajars\PenugasanMengajarResource;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Penugasan Mengajar screen: a list per semester (the active one by
 * default) with Ubah JP, Akhiri and Hapus, and a form that adds several
 * subjects for one rombel at once.
 */
class PenugasanMengajarResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * Batas query satu pembaruan form penugasan yang menampilkan peringatan
     * guru pengganti.
     */
    private const int BATAS_QUERY_PENGGANTI = 35;

    private Semester $ganjil;

    private Semester $lama;

    private Rombel $xa;

    private MataPelajaran $matematika;

    private Ptk $hafida;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');

        $service = app(TahunAjaranService::class);
        $lalu = $service->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27']);
        $aktif = $service->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $service->activate(User::factory()->superAdmin()->create(), $aktif);
        $this->ganjil = $aktif->semester()->where('jenis', 'ganjil')->sole();
        $this->lama = $lalu->semester()->where('jenis', 'genap')->sole();
        $this->xa = $this->rombel($aktif, 'A');
        $this->matematika = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['gelar_belakang' => 'S.Pd.']);
    }

    public function test_operator_opens_the_list_and_the_form(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        $this->get(PenugasanMengajarResource::getUrl('index'))->assertOk()->assertSee('Penugasan Mengajar');
        $this->get(PenugasanMengajarResource::getUrl('create'))->assertOk();
    }

    public function test_user_without_role_cannot_open_any_page(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(PenugasanMengajarResource::getUrl('index'))->assertForbidden();
        $this->get(PenugasanMengajarResource::getUrl('create'))->assertForbidden();
    }

    public function test_the_list_shows_the_active_semester_by_default(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $sekarang = $this->penugasan($this->ganjil, $this->xa);
        $dulu = $this->penugasan($this->lama, $this->rombel($this->lama->tahunAjaran, 'A'));

        Livewire::test(ListPenugasanMengajars::class)
            ->assertCanSeeTableRecords([$sekarang])
            ->assertCanNotSeeTableRecords([$dulu])
            ->assertTableColumnStateSet('guru', 'Hafida, S.Pd.', $sekarang)
            ->assertTableColumnStateSet('mapel', 'MTK Matematika', $sekarang)
            ->assertTableColumnStateSet('status', 'Berjalan', $sekarang);
    }

    /**
     * Repeater::fake gives numeric item keys; allowed here because no error
     * per row is checked. It is undone, so later tests get real uuids.
     */
    public function test_the_form_adds_several_subjects_for_one_rombel(): void
    {
        $undo = Repeater::fake();

        try {
            $this->actingAs(User::factory()->operator()->create());
            $fisika = MataPelajaran::factory()->create(['kode' => 'FIS', 'nama' => 'Fisika']);

            Livewire::test(CreatePenugasanMengajar::class)
                ->assertSchemaStateSet(['semester_id' => $this->ganjil->id])
                ->fillForm([
                    'rombel_id' => $this->xa->id,
                    'baris' => [
                        ['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $this->hafida->id, 'jp' => 4],
                        ['mata_pelajaran_id' => $fisika->id, 'ptk_id' => $this->hafida->id, 'jp' => 3],
                    ],
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertSame([3, 4], PenugasanMengajar::query()->orderBy('jp')->pluck('jp')->all());
        } finally {
            $undo();
        }
    }

    public function test_mapel_yang_dinonaktifkan_saat_form_terbuka_memberi_pesan_yang_jelas(): void
    {
        $undo = Repeater::fake();

        try {
            $operator = User::factory()->operator()->create();
            $this->actingAs($operator);

            $halaman = Livewire::test(CreatePenugasanMengajar::class)
                ->fillForm(['rombel_id' => $this->xa->id, 'baris' => [['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $this->hafida->id, 'jp' => 4]]]);
            app(MataPelajaranService::class)->deactivate($operator, $this->matematika);
            $halaman->call('create');

            $this->assertSame(['Mata pelajaran ini baru saja dinonaktifkan atau diubah menjadi mapel pilihan. Pilih mata pelajaran lain.'], $halaman->errors()->get('data.baris.0.mata_pelajaran_id'));
            $this->assertSame(0, PenugasanMengajar::query()->count());
        } finally {
            $undo();
        }
    }

    public function test_guru_yang_dinonaktifkan_saat_form_terbuka_memberi_pesan_yang_jelas(): void
    {
        $undo = Repeater::fake();

        try {
            $operator = User::factory()->operator()->create();
            $this->actingAs($operator);

            $halaman = Livewire::test(CreatePenugasanMengajar::class)
                ->fillForm(['rombel_id' => $this->xa->id, 'baris' => [['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $this->hafida->id, 'jp' => 4]]]);
            app(PtkService::class)->ubahStatus($operator, $this->hafida, ['status' => 'mutasi', 'tanggal_keluar' => '2026-11-26', 'keterangan_keluar' => 'Mutasi']);
            $halaman->call('create');

            $this->assertSame(['Guru ini baru saja dinonaktifkan. Pilih guru lain.'], $halaman->errors()->get('data.baris.0.ptk_id'));
            $this->assertSame(0, PenugasanMengajar::query()->count());
        } finally {
            $undo();
        }
    }

    /**
     * The repeater keys its rows by uuid, as in the browser (no
     * Repeater::fake): the default row, then one added with "Tambah mata
     * pelajaran". The service refuses the second row (the same subject and
     * teacher as the first) as "baris.1.ptk_id"; the error shows on that
     * row's teacher field, and no notification is needed for it.
     */
    public function test_an_error_on_one_row_is_shown_on_that_row_with_uuid_keys_and_nothing_is_saved(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $baris = ['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $this->hafida->id, 'jp' => 4];

        $halaman = Livewire::test(CreatePenugasanMengajar::class)->set('data.rombel_id', $this->xa->id);
        $pertama = array_key_first($halaman->get('data.baris'));
        $halaman->set("data.baris.{$pertama}", $baris)
            ->callAction(TestAction::make('add')->schemaComponent('baris'));
        $kunci = array_keys($halaman->get('data.baris'));
        $this->assertCount(2, $kunci);
        $this->assertDoesNotMatchRegularExpression('/^\d+$/', (string) $kunci[1]);

        $halaman->set("data.baris.{$kunci[1]}", $baris)
            ->call('create')
            ->assertHasFormErrors(["baris.{$kunci[1]}.ptk_id" => 'Hafida, S.Pd. sudah ada di baris 1 untuk Matematika.'])
            ->assertNotNotified();

        $this->assertSame(0, PenugasanMengajar::query()->count());
    }

    public function test_operator_changes_the_jp_ends_and_deletes_an_assignment(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $ubah = $this->penugasan($this->ganjil, $this->xa);
        $hapus = $this->penugasan($this->ganjil, $this->rombel($this->ganjil->tahunAjaran, 'B'));

        Livewire::test(ListPenugasanMengajars::class)
            ->callAction(TestAction::make('ubahJp')->table($ubah), ['jp' => 6])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('akhiri')->table($ubah), ['tanggal_selesai' => '2026-11-30', 'catatan_selesai' => 'Mutasi'])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('hapus')->table($hapus));

        $this->assertSame([6, '2026-11-30'], [$ubah->fresh()->jp, $ubah->fresh()->tanggal_selesai?->toDateString()]);
        $this->assertNull($hapus->fresh());
    }

    public function test_a_date_outside_the_semester_is_shown_on_the_field(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $penugasan = $this->penugasan($this->ganjil, $this->xa);

        Livewire::test(ListPenugasanMengajars::class)
            ->callAction(TestAction::make('akhiri')->table($penugasan), ['tanggal_selesai' => '2027-02-01', 'catatan_selesai' => 'Mutasi'])
            ->assertHasFormErrors(['tanggal_selesai']);

        $this->assertNull($penugasan->fresh()->tanggal_selesai);
    }

    public function test_ending_an_assignment_the_roster_uses_shows_the_warning_and_needs_confirmation(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $penugasan = $this->penugasan($this->ganjil, $this->xa);
        $this->roster([[Hari::Senin, 1, $penugasan], [Hari::Rabu, 2, $penugasan]]);
        $data = ['tanggal_selesai' => '2026-11-30', 'catatan_selesai' => 'Mutasi'];

        Livewire::test(ListPenugasanMengajars::class)
            ->mountAction(TestAction::make('akhiri')->table($penugasan))
            ->assertMountedActionModalSee('Penugasan ini dipakai roster mulai 2026-11-23 (2 jam).')
            ->setActionData($data)
            ->callMountedAction()
            ->assertHasFormErrors(['konfirmasi'])
            ->setActionData(['konfirmasi' => true])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('2026-11-30', $penugasan->fresh()->tanggal_selesai?->toDateString());
    }

    /**
     * Repeater::fake: tidak ada galat per baris yang diperiksa.
     */
    public function test_a_replacement_teacher_who_clashes_in_the_roster_is_warned_on_the_form(): void
    {
        $undo = Repeater::fake();

        try {
            $this->actingAs(User::factory()->operator()->create());
            $darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
            $lama = $this->penugasan($this->ganjil, $this->xa);
            $xb = PenugasanMengajar::factory()->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $this->rombel($this->ganjil->tahunAjaran, 'B')->id, 'mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $darto->id]);
            $this->roster([[Hari::Senin, 1, $lama], [Hari::Senin, 1, $xb]]);
            $lama->update(['tanggal_selesai' => '2026-11-25', 'catatan_selesai' => 'Mutasi']);

            $halaman = Livewire::test(CreatePenugasanMengajar::class)
                ->fillForm(['rombel_id' => $this->xa->id, 'baris' => [['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $darto->id, 'jp' => 4]]])
                ->assertSeeText('Senin jam ke-1 (X-A Matematika): Darto sudah mengajar X-B Matematika.')
                ->call('create')
                ->assertHasFormErrors(['konfirmasi']);

            $this->assertSame(2, PenugasanMengajar::query()->count());

            $halaman->fillForm(['konfirmasi' => true])
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertSame(3, PenugasanMengajar::query()->count());
        } finally {
            $undo();
        }
    }

    /**
     * Peringatan guru pengganti dihitung sekali per pembaruan form, berapa
     * pun isi roster: jumlah query pembaruan itu punya batas atas tetap.
     */
    public function test_the_replacement_warning_reads_the_roster_with_a_fixed_number_of_queries(): void
    {
        $undo = Repeater::fake();

        try {
            $this->actingAs(User::factory()->operator()->create());
            $darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
            $lama = $this->penugasan($this->ganjil, $this->xa);
            $xb = $this->rombel($this->ganjil->tahunAjaran, 'B');
            $isi = [[Hari::Senin, 1, $lama], [Hari::Senin, 1, PenugasanMengajar::factory()->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $xb->id, 'mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $darto->id])]];

            foreach (range(1, 20) as $nomor) {
                $isi[] = [Hari::from(intdiv($nomor - 1, 5) + 1), ($nomor - 1) % 5 + 2, PenugasanMengajar::factory()->create([
                    'semester_id' => $this->ganjil->id,
                    'rombel_id' => $xb->id,
                    'mata_pelajaran_id' => MataPelajaran::factory()->create(['kode' => "M{$nomor}", 'nama' => "Mapel {$nomor}"])->id,
                    'ptk_id' => $darto->id,
                ])];
            }

            $this->roster($isi);
            $lama->update(['tanggal_selesai' => '2026-11-25', 'catatan_selesai' => 'Mutasi']);
            $halaman = Livewire::test(CreatePenugasanMengajar::class);

            $jumlah = $this->jumlahQuery(fn () => $halaman->fillForm(['rombel_id' => $this->xa->id, 'baris' => [['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $darto->id, 'jp' => 4]]]));

            $this->assertLessThanOrEqual(self::BATAS_QUERY_PENGGANTI, $jumlah, "{$jumlah} query");
            $halaman->assertSeeText('Senin jam ke-1 (X-A Matematika): Darto sudah mengajar X-B Matematika.');
        } finally {
            $undo();
        }
    }

    public function test_an_earlier_semester_offers_no_change(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $dulu = $this->penugasan($this->lama, $this->rombel($this->lama->tahunAjaran, 'A'));

        Livewire::test(ListPenugasanMengajars::class)
            ->filterTable('semester_id', $this->lama->id)
            ->assertCanSeeTableRecords([$dulu])
            ->assertActionHidden(TestAction::make('ubahJp')->table($dulu))
            ->assertActionHidden(TestAction::make('akhiri')->table($dulu))
            ->assertActionHidden(TestAction::make('hapus')->table($dulu));
    }

    private function penugasan(Semester $semester, Rombel $rombel): PenugasanMengajar
    {
        return PenugasanMengajar::factory()->create([
            'semester_id' => $semester->id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $this->matematika->id,
            'ptk_id' => $this->hafida->id,
        ]);
    }

    /**
     * Versi roster terbit mulai Senin 23 November 2026 (sudah berlaku).
     *
     * @param  list<array{Hari, int, PenugasanMengajar}>  $isi
     */
    private function roster(array $isi): void
    {
        $versi = VersiRoster::factory()->terbit('2026-11-23')->create(['semester_id' => $this->ganjil->id]);

        foreach ($isi as [$hari, $jamKe, $penugasan]) {
            EntriRoster::factory()->create(['versi_roster_id' => $versi->id, 'hari' => $hari, 'jam_ke' => $jamKe, 'penugasan_mengajar_id' => $penugasan->id]);
        }
    }

    private function jumlahQuery(Closure $operasi): int
    {
        $jumlah = 0;
        DB::listen(function () use (&$jumlah): void {
            $jumlah++;
        });

        $operasi();

        return $jumlah;
    }

    private function rombel(TahunAjaran $tahunAjaran, string $penanda): Rombel
    {
        return Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => $penanda]);
    }
}
