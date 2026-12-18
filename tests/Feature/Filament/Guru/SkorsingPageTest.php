<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Models\Siswa;
use App\Filament\Guru\Pages\Skorsing;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Halaman Skorsing di panel guru (/guru/skorsing): dibuka guru BK dan kepala
 * sekolah, tetapi hanya BK yang punya aksi catat dan batal. Hari ini 26
 * November 2026. Siswa contoh punya satu skorsing berlaku 23-27 November
 * (catatan "Catatan skorsing BK") dan satu skorsing dibatalkan 2-4 November.
 */
class SkorsingPageTest extends TestCase
{
    use KesiswaanGuruContoh;
    use LazilyRefreshDatabase;

    private User $bk;

    private SkorsingSiswa $berlaku;

    private SkorsingSiswa $dibatalkan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanKesiswaanGuru();
        $this->bk = $this->akunGuruBk();
        $service = app(SkorsingService::class);
        $this->dibatalkan = $service->catat($this->bk, ['siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-02', 'tanggal_selesai' => '2026-11-04']);
        $service->batal($this->bk, $this->dibatalkan, 'Salah catat');
        $this->dibatalkan->refresh();
        $this->berlaku = $service->catat($this->bk, ['siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-23', 'tanggal_selesai' => '2026-11-27', 'catatan' => 'Catatan skorsing BK']);
    }

    private function halaman(): Testable
    {
        return Livewire::test(Skorsing::class);
    }

    public function test_bk_and_the_principal_open_the_page_and_see_the_menu(): void
    {
        foreach ([$this->bk, $this->akunKepalaSekolah()] as $akun) {
            $this->actingAs($akun)->get('/guru/skorsing')->assertOk()->assertSeeText('Skorsing');
            $this->assertTrue(Skorsing::shouldRegisterNavigation());
        }
    }

    public function test_nobody_else_opens_the_page_or_sees_the_menu(): void
    {
        foreach ([$this->akunGuru(), $this->akunPembina(), $this->akunWaliKelas($this->rombel), User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get('/guru/skorsing')->assertForbidden();
            $this->assertFalse(Skorsing::shouldRegisterNavigation());
            Livewire::test(Skorsing::class)->assertForbidden();
        }
    }

    public function test_a_panel_role_on_a_homeroom_teacher_does_not_open_the_page(): void
    {
        $akun = $this->akunWaliKelas($this->rombel);

        foreach ([Peran::Operator->value, Peran::SuperAdmin->value] as $peran) {
            $akun->syncRoles([$peran]);

            $this->actingAs($akun)->get('/guru/skorsing')->assertForbidden();
            $this->assertFalse(Skorsing::shouldRegisterNavigation());
            Livewire::test(Skorsing::class)->assertForbidden();
        }
    }

    public function test_the_table_shows_active_skorsing_by_default_with_its_columns(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->assertCanSeeTableRecords([$this->berlaku])
            ->assertCanNotSeeTableRecords([$this->dibatalkan])
            ->assertTableColumnStateSet('siswa.user.name', $this->siswa->user->name, $this->berlaku)
            ->assertTableColumnStateSet('rombel.nama', $this->rombel->nama, $this->berlaku)
            ->assertTableColumnFormattedStateSet('tanggal_mulai', '23 Nov 2026', $this->berlaku)
            ->assertTableColumnFormattedStateSet('tanggal_selesai', '27 Nov 2026', $this->berlaku)
            ->assertTableColumnStateSet('status_label', 'Berlaku', $this->berlaku)
            ->assertTableColumnStateSet('catatan', 'Catatan skorsing BK', $this->berlaku);
    }

    public function test_the_status_filter_shows_cancelled_skorsing(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->filterTable('status', 'dibatalkan')
            ->assertCanSeeTableRecords([$this->dibatalkan])
            ->assertCanNotSeeTableRecords([$this->berlaku])
            ->assertTableColumnStateSet('status_label', 'Dibatalkan', $this->dibatalkan);
    }

    public function test_the_principal_sees_the_table_but_has_no_record_or_cancel_action(): void
    {
        $this->actingAs($this->akunKepalaSekolah());

        $this->halaman()
            ->assertCanSeeTableRecords([$this->berlaku])
            ->assertActionHidden('catat')
            ->assertActionHidden(TestAction::make('batal')->table($this->berlaku));
    }

    public function test_bk_sees_the_record_action_and_the_cancel_button_only_for_active_rows(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->assertActionVisible('catat')
            ->assertActionVisible(TestAction::make('batal')->table($this->berlaku))
            ->filterTable('status', 'dibatalkan')
            ->assertActionHidden(TestAction::make('batal')->table($this->dibatalkan));
    }

    public function test_bk_records_a_skorsing_through_the_service(): void
    {
        $siswaLain = $this->siswaBaru();
        $dasar = $this->dasarTahap80($siswaLain);
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction('catat', ['siswa_id' => $siswaLain->id, 'tanggal_mulai' => '2026-11-30', 'tanggal_selesai' => '2026-12-04', 'tindak_lanjut_poin_id' => $dasar->id, 'catatan' => 'Skorsing satu minggu'])
            ->assertHasNoFormErrors()
            ->assertNotified('Skorsing dicatat');

        $skorsing = SkorsingSiswa::query()->where('siswa_id', $siswaLain->id)->sole();
        $this->assertSame(['2026-11-30', '2026-12-04', $dasar->id, 'Skorsing satu minggu', $this->bk->id, $this->rombel->id], [$skorsing->tanggal_mulai->toDateString(), $skorsing->tanggal_selesai->toDateString(), $skorsing->tindak_lanjut_poin_id, $skorsing->catatan, $skorsing->dicatat_oleh, $skorsing->rombel_id]);
        $this->assertSame(1, Activity::query()->where('event', 'skorsing_dicatat')->where('subject_id', $siswaLain->id)->count());
    }

    public function test_the_basis_is_optional(): void
    {
        $siswaLain = $this->siswaBaru();
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction('catat', ['siswa_id' => $siswaLain->id, 'tanggal_mulai' => '2026-11-30', 'tanggal_selesai' => '2026-12-04'])
            ->assertHasNoFormErrors();

        $this->assertNull(SkorsingSiswa::query()->where('siswa_id', $siswaLain->id)->sole()->tindak_lanjut_poin_id);
    }

    public function test_an_overlapping_skorsing_is_refused_on_the_start_date_field(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction('catat', ['siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-26', 'tanggal_selesai' => '2026-12-02'])
            ->assertHasFormErrors(['tanggal_mulai']);

        $this->assertSame(2, SkorsingSiswa::query()->count());
    }

    public function test_an_end_date_before_the_start_date_is_refused_on_its_field(): void
    {
        $siswaLain = $this->siswaBaru();
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction('catat', ['siswa_id' => $siswaLain->id, 'tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-11-30'])
            ->assertHasFormErrors(['tanggal_selesai']);
    }

    public function test_the_date_errors_disappear_when_the_wrong_date_is_corrected_without_saving_again(): void
    {
        $siswaLain = $this->siswaBaru();
        $this->actingAs($this->bk);

        $halaman = $this->halaman()
            ->mountAction('catat')
            ->fillForm(['siswa_id' => $siswaLain->id, 'tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-11-30'])
            ->callMountedAction()
            ->assertHasFormErrors(['tanggal_selesai']);

        $halaman->set('mountedActions.0.data.tanggal_selesai', '2026-12-08');

        $this->assertSame([], array_keys($halaman->errors()->toArray()));
    }

    public function test_an_error_on_the_start_date_disappears_when_the_end_date_is_corrected(): void
    {
        $this->actingAs($this->bk);

        $halaman = $this->halaman()
            ->mountAction('catat')
            ->fillForm(['siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-26', 'tanggal_selesai' => '2026-12-02'])
            ->callMountedAction()
            ->assertHasFormErrors(['tanggal_mulai']);

        $halaman->set('mountedActions.0.data.tanggal_selesai', '2026-11-25');

        $this->assertSame([], array_keys($halaman->errors()->toArray()));
    }

    public function test_an_error_on_the_end_date_disappears_when_the_start_date_is_corrected(): void
    {
        $siswaLain = $this->siswaBaru();
        $this->actingAs($this->bk);

        $halaman = $this->halaman()
            ->mountAction('catat')
            ->fillForm(['siswa_id' => $siswaLain->id, 'tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-11-30'])
            ->callMountedAction()
            ->assertHasFormErrors(['tanggal_selesai']);

        $halaman->set('mountedActions.0.data.tanggal_mulai', '2026-11-28');

        $this->assertSame([], array_keys($halaman->errors()->toArray()));
    }

    public function test_required_fields_are_refused_on_the_form(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction('catat', [])
            ->assertHasFormErrors(['siswa_id', 'tanggal_mulai', 'tanggal_selesai']);
    }

    public function test_the_basis_must_be_tier_80_of_the_same_student(): void
    {
        $siswaLain = $this->siswaBaru();
        $dasarMilikLain = $this->dasarTahap80($this->siswa);
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction('catat', ['siswa_id' => $siswaLain->id, 'tanggal_mulai' => '2026-11-30', 'tanggal_selesai' => '2026-12-04', 'tindak_lanjut_poin_id' => $dasarMilikLain->id])
            ->assertHasFormErrors(['tindak_lanjut_poin_id']);

        $this->assertSame(0, SkorsingSiswa::query()->where('siswa_id', $siswaLain->id)->count());
    }

    public function test_bk_cancels_a_skorsing_with_a_reason(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction(TestAction::make('batal')->table($this->berlaku), ['alasan' => 'Orang tua keberatan, keputusan ditinjau'])
            ->assertHasNoFormErrors()
            ->assertNotified('Skorsing dibatalkan');

        $skorsing = $this->berlaku->fresh();
        $this->assertNotNull($skorsing->dibatalkan_pada);
        $this->assertSame([$this->bk->id, 'Orang tua keberatan, keputusan ditinjau'], [$skorsing->dibatalkan_oleh, $skorsing->alasan_batal]);
        $this->assertSame(1, Activity::query()->where('event', 'skorsing_dibatalkan')->where('properties->skorsing_id', $this->berlaku->id)->count());
        $this->halaman()->assertCanNotSeeTableRecords([$this->berlaku]);
    }

    public function test_an_empty_or_blank_reason_is_refused_and_nothing_is_cancelled(): void
    {
        $this->actingAs($this->bk);

        foreach (['', '   '] as $alasan) {
            $this->halaman()
                ->callAction(TestAction::make('batal')->table($this->berlaku), ['alasan' => $alasan])
                ->assertHasFormErrors(['alasan']);
        }

        $this->assertNull($this->berlaku->fresh()->dibatalkan_pada);
    }

    public function test_the_basis_choices_depend_on_the_chosen_student(): void
    {
        $dasar = $this->dasarTahap80($this->siswa);
        $this->actingAs($this->bk);

        $halaman = $this->halaman()->mountAction('catat');

        $halaman->fillForm(['siswa_id' => $this->siswa->id]);
        $this->assertSame([$dasar->id], array_keys($halaman->instance()->getSchemaComponent('mountedActionSchema0.tindak_lanjut_poin_id')->getOptions()));

        $halaman->fillForm(['siswa_id' => $this->siswaBaru()->id]);
        $this->assertSame([], $halaman->instance()->getSchemaComponent('mountedActionSchema0.tindak_lanjut_poin_id')->getOptions());
    }

    /**
     * Fixture: tindak lanjut tahap 80 yang menunggu (Service poin hanya
     * membuatnya dari total).
     */
    private function dasarTahap80(Siswa $siswa): TindakLanjutPoin
    {
        return TindakLanjutPoin::query()->create([
            'siswa_id' => $siswa->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'tahap' => TahapPoin::Tahap80->value,
            'total_saat_tercapai' => 85,
            'tercapai_pada' => '2026-11-21',
            'status' => StatusTindakLanjut::Menunggu,
        ]);
    }
}
