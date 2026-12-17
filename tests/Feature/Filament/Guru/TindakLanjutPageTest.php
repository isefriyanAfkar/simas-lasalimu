<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\SuratTindakLanjut;
use App\Filament\Guru\Pages\TindakLanjut;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Halaman Tindak Lanjut di panel guru (/guru/tindak-lanjut), hanya untuk
 * guru BK. Hari ini 26 November 2026. Siswa contoh punya satu pelanggaran 30
 * poin, jadi ada satu tindak lanjut tahap 25 berstatus menunggu.
 */
class TindakLanjutPageTest extends TestCase
{
    use KesiswaanGuruContoh;
    use LazilyRefreshDatabase;

    private User $bk;

    private CatatanPoin $pemicu;

    private TindakLanjutPoin $tugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanKesiswaanGuru();
        $this->aturan('I.A.1')->update(['poin' => 30]);
        $this->bk = $this->akunGuruBk();
        $this->pemicu = $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', 'Pemicu');
        $this->tugas = TindakLanjutPoin::query()->sole();
        $this->lengkapiPengaturanSurat();
    }

    /**
     * Fixture: kepala sekolah, tempat tanda tangan, dan nama sekolah untuk
     * kop dan tanda tangan surat.
     */
    private function lengkapiPengaturanSurat(): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->nama_sekolah = 'SMA Negeri 1 Lasalimu';
        $pengaturan->kepala_sekolah_ptk_id = $this->akunGuru()->ptk->id;
        $pengaturan->tempat_tanda_tangan = 'Lasalimu';
        $pengaturan->save();
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);
    }

    private function halaman(): Testable
    {
        return Livewire::test(TindakLanjut::class);
    }

    public function test_bk_opens_the_page_and_sees_the_menu(): void
    {
        $this->actingAs($this->bk)->get('/guru/tindak-lanjut')->assertOk()->assertSeeText('Tindak Lanjut');
        $this->assertTrue(TindakLanjut::shouldRegisterNavigation());
    }

    public function test_nobody_but_bk_opens_the_page_or_sees_the_menu(): void
    {
        foreach ([$this->akunGuru(), $this->akunPembina(), $this->akunKepalaSekolah(), $this->akunWaliKelas($this->rombel)] as $akun) {
            $this->actingAs($akun)->get('/guru/tindak-lanjut')->assertForbidden();
            $this->assertFalse(TindakLanjut::shouldRegisterNavigation());
            Livewire::test(TindakLanjut::class)->assertForbidden();
        }
    }

    public function test_the_table_shows_waiting_follow_ups_by_default_with_their_columns(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->assertCanSeeTableRecords([$this->tugas])
            ->assertTableColumnStateSet('siswa.user.name', $this->siswa->user->name, $this->tugas)
            ->assertTableColumnStateSet('rombel_nama', $this->rombel->nama, $this->tugas)
            ->assertTableColumnStateSet('tahap_label', 'Tahap 25 poin', $this->tugas)
            ->assertTableColumnStateSet('total_saat_tercapai', 30, $this->tugas)
            ->assertTableColumnStateSet('status_label', 'Menunggu', $this->tugas);
    }

    public function test_secondary_columns_are_hidden_on_small_screens(): void
    {
        $this->actingAs($this->bk);

        $tabel = $this->halaman()->instance()->getTable();

        foreach (['siswa.user.name', 'tahap_label', 'status_label'] as $kolom) {
            $this->assertNull($tabel->getColumn($kolom)->getVisibleFrom(), "Kolom {$kolom} harus tampil di semua lebar.");
        }

        foreach (['rombel_nama', 'total_saat_tercapai', 'tercapai_pada', 'tanggal_tindakan', 'hasil', 'nomor_surat', 'penangan.name', 'alasan_gugur'] as $kolom) {
            $this->assertSame('md', $tabel->getColumn($kolom)->getVisibleFrom(), "Kolom {$kolom} harus tersembunyi di bawah lebar md.");
        }
    }

    public function test_the_status_filter_separates_waiting_completed_and_dropped_rows(): void
    {
        $selesai = $this->tindakLanjutLain(StatusTindakLanjut::Selesai);
        $gugur = $this->tindakLanjutLain(StatusTindakLanjut::Gugur);
        $this->actingAs($this->bk);

        $this->halaman()
            ->assertCanSeeTableRecords([$this->tugas])
            ->assertCanNotSeeTableRecords([$selesai, $gugur])
            ->filterTable('status', 'selesai')
            ->assertCanSeeTableRecords([$selesai])
            ->assertCanNotSeeTableRecords([$this->tugas, $gugur])
            ->filterTable('status', 'gugur')
            ->assertCanSeeTableRecords([$gugur])
            ->assertCanNotSeeTableRecords([$this->tugas, $selesai]);
    }

    public function test_bk_completes_a_follow_up_through_the_service(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction(TestAction::make('selesaikan')->table($this->tugas), ['tanggal_tindakan' => '2026-11-25', 'hasil' => 'Peringatan tertulis diberikan', 'catatan' => 'Orang tua hadir', 'nomor_surat' => '421/SP/2026'])
            ->assertHasNoFormErrors()
            ->assertNotified('Tindak lanjut diselesaikan');

        $tugas = $this->tugas->fresh();
        $this->assertSame(StatusTindakLanjut::Selesai, $tugas->status);
        $this->assertSame([$this->bk->id, 'Peringatan tertulis diberikan', 'Orang tua hadir', '421/SP/2026', '2026-11-25'], [$tugas->ditangani_oleh, $tugas->hasil, $tugas->catatan, $tugas->nomor_surat, $tugas->tanggal_tindakan?->toDateString()]);
        $this->assertSame(1, Activity::query()->where('event', 'tindak_lanjut_diselesaikan')->count());
        $this->halaman()->assertCanNotSeeTableRecords([$tugas]);
    }

    public function test_the_completion_form_defaults_the_date_to_today(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->mountAction(TestAction::make('selesaikan')->table($this->tugas))
            ->assertActionDataSet(['tanggal_tindakan' => '2026-11-26']);
    }

    public function test_a_future_date_and_an_empty_result_are_refused_on_their_fields(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction(TestAction::make('selesaikan')->table($this->tugas), ['tanggal_tindakan' => '2026-11-27', 'hasil' => 'Selesai'])
            ->assertHasFormErrors(['tanggal_tindakan']);
        $this->halaman()
            ->callAction(TestAction::make('selesaikan')->table($this->tugas), ['tanggal_tindakan' => '2026-11-25', 'hasil' => '  '])
            ->assertHasFormErrors(['hasil']);

        $this->assertSame(StatusTindakLanjut::Menunggu, $this->tugas->fresh()->status);
    }

    public function test_a_follow_up_that_dropped_out_can_no_longer_be_completed(): void
    {
        $this->actingAs($this->bk);
        $halaman = $this->halaman()->assertActionVisible(TestAction::make('selesaikan')->table($this->tugas));

        $this->service()->batal($this->bk, $this->pemicu, 'Salah catat');

        $halaman
            ->filterTable('status', 'gugur')
            ->assertCanSeeTableRecords([$this->tugas])
            ->assertActionHidden(TestAction::make('selesaikan')->table($this->tugas->fresh()));
        $this->assertSame(StatusTindakLanjut::Gugur, $this->tugas->fresh()->status);
        $this->assertNull($this->tugas->fresh()->hasil);
    }

    public function test_the_complete_button_is_hidden_for_completed_rows(): void
    {
        $selesai = $this->tindakLanjutLain(StatusTindakLanjut::Selesai);
        $this->actingAs($this->bk);

        $this->halaman()->filterTable('status', 'selesai')->assertActionHidden(TestAction::make('selesaikan')->table($selesai));
    }

    public function test_the_print_button_shows_for_waiting_and_completed_rows_but_not_for_dropped_rows(): void
    {
        $selesai = $this->tindakLanjutLain(StatusTindakLanjut::Selesai);
        $gugur = $this->tindakLanjutLain(StatusTindakLanjut::Gugur);
        $this->actingAs($this->bk);

        $this->halaman()
            ->assertActionVisible(TestAction::make('cetakSurat')->table($this->tugas))
            ->filterTable('status', 'selesai')
            ->assertActionVisible(TestAction::make('cetakSurat')->table($selesai))
            ->filterTable('status', 'gugur')
            ->assertActionHidden(TestAction::make('cetakSurat')->table($gugur));
    }

    public function test_the_print_dialog_asks_for_the_meeting_details_only_on_stages_50_70_and_80(): void
    {
        $tahap50 = $this->tindakLanjutLain(StatusTindakLanjut::Menunggu);
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction(TestAction::make('cetakSurat')->table($tahap50), ['nomor_surat' => '421/SP/2026'])
            ->assertHasFormErrors(['hari' => 'required', 'tanggal' => 'required', 'pukul' => 'required', 'tempat' => 'required'])
            ->assertNoFileDownloaded();
        $this->halaman()
            ->callAction(TestAction::make('cetakSurat')->table($this->tugas), ['nomor_surat' => '421/SP/2026'])
            ->assertHasNoFormErrors()
            ->assertFileDownloaded("surat-tindak-lanjut-{$this->siswa->nis}-tahap-25.pdf");
    }

    public function test_the_letter_number_is_required_and_prefilled_from_the_stored_number_of_a_completed_row(): void
    {
        $selesai = $this->tindakLanjutLain(StatusTindakLanjut::Selesai);
        $selesai->update(['nomor_surat' => 'NS-TERSIMPAN']);
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction(TestAction::make('cetakSurat')->table($this->tugas), ['nomor_surat' => ''])
            ->assertHasFormErrors(['nomor_surat' => 'required']);
        $this->halaman()
            ->mountAction(TestAction::make('cetakSurat')->table($this->tugas))
            ->assertActionDataSet(['nomor_surat' => null]);
        $this->halaman()
            ->filterTable('status', 'selesai')
            ->mountAction(TestAction::make('cetakSurat')->table($selesai))
            ->assertActionDataSet(['nomor_surat' => 'NS-TERSIMPAN']);
    }

    public function test_printing_a_stage_50_letter_downloads_the_pdf_and_stores_nothing(): void
    {
        $tahap50 = $this->tindakLanjutLain(StatusTindakLanjut::Menunggu);
        $this->actingAs($this->bk);
        $logSebelum = Activity::query()->count();

        $this->halaman()
            ->callAction(TestAction::make('cetakSurat')->table($tahap50), ['nomor_surat' => '421/SP/2026', 'hari' => 'Senin', 'tanggal' => '2026-11-30', 'pukul' => '08.00 WITA', 'tempat' => 'Ruang BK'])
            ->assertHasNoFormErrors()
            ->assertFileDownloaded("surat-tindak-lanjut-{$tahap50->siswa->nis}-tahap-50.pdf");

        $this->assertNull($tahap50->fresh()->nomor_surat);
        $this->assertSame($logSebelum, Activity::query()->count());
    }

    public function test_a_missing_principal_is_shown_as_a_notification(): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = null;
        $pengaturan->save();
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);
        app()->forgetInstance(SuratTindakLanjut::class);
        $this->actingAs($this->bk);

        $this->halaman()
            ->callAction(TestAction::make('cetakSurat')->table($this->tugas), ['nomor_surat' => '421/SP/2026'])
            ->assertNotified('Kepala sekolah belum diatur. Pilih kepala sekolah di Pengaturan Sekolah.')
            ->assertNoFileDownloaded();
    }

    /**
     * Fixture: tindak lanjut siswa lain dengan status tertentu (Service
     * hanya membuat yang menunggu dari poin).
     */
    private function tindakLanjutLain(StatusTindakLanjut $status): TindakLanjutPoin
    {
        return TindakLanjutPoin::query()->create([
            'siswa_id' => $this->siswaBaru()->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'tahap' => 50,
            'total_saat_tercapai' => 55,
            'tercapai_pada' => now(),
            'status' => $status,
        ]);
    }
}
