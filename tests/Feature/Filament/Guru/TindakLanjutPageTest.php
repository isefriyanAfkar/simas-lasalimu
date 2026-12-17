<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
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
