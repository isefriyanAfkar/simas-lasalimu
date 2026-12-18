<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\People\Models\Siswa;
use App\Filament\Guru\Pages\CatatPelanggaran;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Throwable;

/**
 * Halaman Catat Pelanggaran di panel guru (/guru/catat-pelanggaran), untuk
 * guru BK dan Pembina Kesiswaan. Hari ini 26 November 2026. I.A.1 (10 poin)
 * adalah butir biasa, I.B.1 (20 poin) butir rahasia.
 */
class CatatPelanggaranPageTest extends TestCase
{
    use KesiswaanGuruContoh;
    use LazilyRefreshDatabase;

    private User $bk;

    private User $pembina;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanKesiswaanGuru();
        $this->aturan('I.A.1')->update(['poin' => 10]);
        $this->aturan('I.B.1')->update(['poin' => 20]);
        $this->bk = $this->akunGuruBk();
        $this->pembina = $this->akunPembina();
    }

    private function halaman(): Testable
    {
        return Livewire::test(CatatPelanggaran::class);
    }

    public function test_bk_and_the_pembina_open_the_page_and_see_the_menu(): void
    {
        foreach ([$this->bk, $this->pembina] as $akun) {
            $this->actingAs($akun)->get('/guru/catat-pelanggaran')->assertOk()->assertSeeText('Catat Pelanggaran');
            $this->assertTrue(CatatPelanggaran::shouldRegisterNavigation());
        }
    }

    public function test_an_ordinary_teacher_the_principal_and_a_homeroom_teacher_get_403_and_no_menu(): void
    {
        foreach ([$this->akunGuru(), $this->akunKepalaSekolah(), $this->akunWaliKelas($this->rombel)] as $akun) {
            $this->actingAs($akun)->get('/guru/catat-pelanggaran')->assertForbidden();
            $this->assertFalse(CatatPelanggaran::shouldRegisterNavigation());
            Livewire::test(CatatPelanggaran::class)->assertForbidden();
        }
    }

    /**
     * Cakupan hanya menurut peran kesiswaan: peran panel operator atau super
     * admin pada akun wali kelas tidak membuka halaman pencatatan, jadi
     * pilihan siswa dan penyimpanan untuk rombel lain tidak pernah
     * terjangkau (halaman, pilihan, dan aksi simpan semuanya di balik 403).
     */
    #[DataProvider('peranPanelYangBukanPeranKesiswaan')]
    public function test_a_panel_role_on_a_homeroom_teacher_does_not_open_the_recording_page(string $peran): void
    {
        $akun = $this->akunWaliKelas($this->rombel);
        $akun->assignRole($peran);
        $lain = Siswa::factory()->create();
        PenempatanRombel::factory()->for($lain)->for(Rombel::factory()->for($this->tahunAjaran)->create())->create();

        $this->actingAs($akun)->get('/guru/catat-pelanggaran')->assertForbidden();
        $this->assertFalse(CatatPelanggaran::shouldRegisterNavigation());
        Livewire::test(CatatPelanggaran::class)
            ->assertForbidden();
        $this->assertSame(0, CatatanPoin::query()->where('siswa_id', $lain->id)->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function peranPanelYangBukanPeranKesiswaan(): array
    {
        return ['operator' => [Peran::Operator->value], 'super admin' => [Peran::SuperAdmin->value]];
    }

    public function test_the_table_lists_active_year_violations_only_with_their_columns(): void
    {
        $pelanggaran = $this->service()->catatPelanggaran($this->pembina, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', 'Terlambat apel');
        $prestasi = $this->service()->catatPrestasi($this->pembina, $this->siswa, $this->aturan('P.1'), '2026-11-20', null);
        $this->actingAs($this->pembina);

        $this->halaman()
            ->assertCanSeeTableRecords([$pelanggaran])
            ->assertCanNotSeeTableRecords([$prestasi])
            ->assertTableColumnStateSet('siswa.user.name', $this->siswa->user->name, $pelanggaran)
            ->assertTableColumnStateSet('rombel_nama', $this->rombel->nama, $pelanggaran)
            ->assertTableColumnStateSet('butir', 'I.A.1 — '.$this->aturan('I.A.1')->uraian, $pelanggaran)
            ->assertTableColumnStateSet('poin', 10, $pelanggaran)
            ->assertTableColumnStateSet('status', 'Berlaku', $pelanggaran);
    }

    public function test_secret_rows_show_for_bk_but_never_for_the_pembina(): void
    {
        $rahasia = $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.B.1'), '2026-11-20', 'Rincian rahasia');
        $biasa = $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-21', null);

        $this->actingAs($this->bk);
        $this->halaman()->assertCanSeeTableRecords([$rahasia, $biasa]);

        $this->actingAs($this->pembina);
        $this->halaman()
            ->assertCanSeeTableRecords([$biasa])
            ->assertCanNotSeeTableRecords([$rahasia])
            ->assertDontSee('I.B.1')
            ->assertDontSee('Rincian rahasia');
        $this->assertCount(1, $this->halaman()->instance()->getTableRecords());
    }

    public function test_the_pembina_records_a_violation_through_the_service(): void
    {
        $this->actingAs($this->pembina);

        $this->halaman()
            ->callAction('catatPelanggaran', ['siswa_id' => $this->siswa->id, 'aturan_poin_id' => $this->aturan('I.A.1')->id, 'tanggal' => '2026-11-25', 'keterangan' => 'Tidak berseragam'])
            ->assertHasNoFormErrors()
            ->assertNotified('Pelanggaran dicatat');

        $catatan = CatatanPoin::query()->sole();
        $this->assertSame([$this->siswa->id, 10, '2026-11-25', 'Tidak berseragam', $this->pembina->id, 'pelanggaran'], [$catatan->siswa_id, $catatan->poin, $catatan->tanggal->toDateString(), $catatan->keterangan, $catatan->dicatat_oleh, $catatan->jenis->value]);
        $this->assertSame(10, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_pelanggaran);
        $this->assertSame(1, Activity::query()->where('event', 'pelanggaran_dicatat')->count());
        $this->halaman()->assertCanSeeTableRecords([$catatan]);
    }

    public function test_bk_records_a_secret_violation_and_the_log_is_generic(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction('catatPelanggaran', ['siswa_id' => $this->siswa->id, 'aturan_poin_id' => $this->aturan('I.B.1')->id, 'tanggal' => '2026-11-25', 'keterangan' => 'Rincian rahasia'])
            ->assertHasNoFormErrors()
            ->assertNotified('Pelanggaran dicatat');

        $catatan = CatatanPoin::query()->sole();
        $this->assertTrue($catatan->rahasia);
        $this->assertSame(20, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_pelanggaran);
        $log = Activity::query()->where('event', 'catatan_rahasia_dicatat')->sole();
        $this->assertSame(['rahasia' => true], $log->properties->all());
        $this->assertStringNotContainsString('Rincian rahasia', (string) json_encode($log->getAttributes()));
    }

    public function test_the_pembina_gets_no_secret_rule_and_the_refusal_shows_on_the_rule_field(): void
    {
        $this->actingAs($this->pembina);

        $this->halaman()
            ->callAction('catatPelanggaran', ['siswa_id' => $this->siswa->id, 'aturan_poin_id' => $this->aturan('I.B.1')->id, 'tanggal' => '2026-11-25'])
            ->assertHasFormErrors(['aturan_poin_id']);

        $this->assertSame(0, CatatanPoin::query()->count());
        $this->assertSame(0, Activity::query()->where('event', 'catatan_rahasia_dicatat')->count());
    }

    public function test_the_service_refusal_for_a_student_without_a_rombel_shows_on_the_student_field(): void
    {
        $tanpaRombel = Siswa::factory()->create();
        $this->actingAs($this->pembina);

        $this->halaman()
            ->callAction('catatPelanggaran', ['siswa_id' => $tanpaRombel->id, 'aturan_poin_id' => $this->aturan('I.A.1')->id, 'tanggal' => '2026-11-25'])
            ->assertHasFormErrors(['siswa_id']);

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_the_date_defaults_to_today_and_a_future_date_is_refused_on_the_date_field(): void
    {
        $this->actingAs($this->pembina);

        $this->halaman()->mountAction('catatPelanggaran')->assertActionDataSet(['tanggal' => '2026-11-26']);
        $this->halaman()
            ->callAction('catatPelanggaran', ['siswa_id' => $this->siswa->id, 'aturan_poin_id' => $this->aturan('I.A.1')->id, 'tanggal' => '2026-11-27'])
            ->assertHasFormErrors(['tanggal']);

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_a_future_date_shows_the_same_message_as_the_service_on_the_date_field(): void
    {
        $this->actingAs($this->pembina);

        $halaman = $this->halaman()
            ->callAction('catatPelanggaran', ['siswa_id' => $this->siswa->id, 'aturan_poin_id' => $this->aturan('I.A.1')->id, 'tanggal' => '2026-11-27'])
            ->assertHasFormErrors(['tanggal']);

        $this->assertSame(
            ['Tanggal tidak boleh sesudah hari ini.'],
            $halaman->errors()->get('mountedActions.0.data.tanggal'),
        );
        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_an_achievement_rule_is_not_offered_on_this_page(): void
    {
        $this->actingAs($this->pembina);

        $this->halaman()
            ->callAction('catatPelanggaran', ['siswa_id' => $this->siswa->id, 'aturan_poin_id' => $this->aturan('P.1')->id, 'tanggal' => '2026-11-25'])
            ->assertHasFormErrors(['aturan_poin_id']);

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_the_student_picker_offers_every_active_student_to_bk_and_the_pembina(): void
    {
        $siswaLain = Siswa::factory()->create();
        PenempatanRombel::factory()->for($siswaLain)->for(Rombel::factory()->for($this->tahunAjaran)->create())->create();
        $this->actingAs($this->pembina);

        $this->halaman()
            ->callAction('catatPelanggaran', ['siswa_id' => $siswaLain->id, 'aturan_poin_id' => $this->aturan('I.A.1')->id, 'tanggal' => '2026-11-25'])
            ->assertHasNoFormErrors();

        $this->assertSame($siswaLain->id, CatatanPoin::query()->sole()->siswa_id);
    }

    public function test_bk_cancels_a_violation_with_a_reason_and_the_total_drops(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pembina, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction(TestAction::make('batalkan')->table($catatan), ['alasan' => 'Salah siswa'])
            ->assertHasNoFormErrors()
            ->assertNotified('Catatan pelanggaran dibatalkan');

        $catatan = $catatan->fresh();
        $this->assertSame(['Salah siswa', $this->bk->id], [$catatan->alasan_batal, $catatan->dibatalkan_oleh]);
        $this->assertSame(0, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_pelanggaran);
        $this->halaman()
            ->assertTableColumnStateSet('status', 'Dibatalkan', $catatan)
            ->assertActionHidden(TestAction::make('batalkan')->table($catatan));
    }

    public function test_cancelling_without_a_reason_is_refused_on_the_reason_field(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pembina, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction(TestAction::make('batalkan')->table($catatan), ['alasan' => '  '])
            ->assertHasFormErrors(['alasan']);

        $this->assertNull($catatan->fresh()->dibatalkan_pada);
    }

    public function test_the_pembina_has_no_cancel_button_and_a_direct_call_changes_nothing(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pembina, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->actingAs($this->pembina);

        $halaman = $this->halaman()->assertActionHidden(TestAction::make('batalkan')->table($catatan));

        try {
            $halaman->callAction(TestAction::make('batalkan')->table($catatan), ['alasan' => 'Mau batal']);
        } catch (Throwable) {
            // Penolakan lewat galat uji juga sah; yang dibuktikan adalah catatan tidak berubah.
        }

        $this->assertNull($catatan->fresh()->dibatalkan_pada);
        $this->assertSame(10, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_pelanggaran);
        $this->assertSame(0, Activity::query()->where('event', 'catatan_dibatalkan')->count());
    }

    public function test_a_secret_row_cannot_be_cancelled_by_the_pembina_even_by_a_direct_call(): void
    {
        $rahasia = $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.B.1'), '2026-11-20', null);
        $this->actingAs($this->pembina);

        try {
            $this->halaman()->callAction(TestAction::make('batalkan')->table($rahasia), ['alasan' => 'Mau batal']);
        } catch (Throwable) {
            // Baris tidak ada di tabel Pembina; yang dibuktikan adalah catatan tidak berubah.
        }

        $this->assertNull($rahasia->fresh()->dibatalkan_pada);
    }

    public function test_the_cancel_button_is_hidden_for_automatic_rows_even_for_bk(): void
    {
        $otomatis = $this->service()->catatPelanggaran($this->pembina, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $otomatis->update(['sumber' => 'otomatis', 'pemicu' => 'terlambat']);
        $this->actingAs($this->bk);

        $this->halaman()->assertActionHidden(TestAction::make('batalkan')->table($otomatis->fresh()));
    }

    public function test_the_cancel_button_is_hidden_on_an_opening_balance_row_for_bk(): void
    {
        $saldo = $this->service()->catatSaldoAwal(User::factory()->operator()->create(), $this->siswa, 30, 'Dari aplikasi lama');
        $this->actingAs($this->bk);

        $this->halaman()
            ->assertCanSeeTableRecords([$saldo])
            ->assertActionHidden(TestAction::make('batalkan')->table($saldo));
    }

    public function test_a_direct_call_by_bk_does_not_cancel_an_opening_balance(): void
    {
        $saldo = $this->service()->catatSaldoAwal(User::factory()->operator()->create(), $this->siswa, 30, 'Dari aplikasi lama');
        $this->actingAs($this->bk);

        try {
            $this->halaman()->callAction(TestAction::make('batalkan')->table($saldo), ['alasan' => 'Mau batal']);
        } catch (Throwable) {
            // Penolakan lewat galat uji juga sah; yang dibuktikan adalah saldo awal tidak berubah.
        }

        $this->assertNull($saldo->fresh()->dibatalkan_pada);
        $this->assertSame(30, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_pelanggaran);
    }

    public function test_bk_still_sees_the_cancel_button_on_an_ordinary_manual_violation(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pembina, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->actingAs($this->bk);

        $this->halaman()->assertActionVisible(TestAction::make('batalkan')->table($catatan));
    }

    public function test_the_cancel_dialog_names_the_student_the_rule_and_the_points_of_the_record(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pembina, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->actingAs($this->bk);

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($catatan))
            ->assertMountedActionModalSee('Batalkan pelanggaran '.$this->siswa->user->name.': I.A.1 — '.$this->aturan('I.A.1')->uraian.' (10 poin)? Poin ini dikurangkan dari total siswa. Catatannya tidak dihapus dan tetap terlihat sebagai dibatalkan.');
    }
}
