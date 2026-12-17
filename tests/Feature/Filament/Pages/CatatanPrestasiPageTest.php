<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Filament\Pages\CatatanPrestasi;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Layar Catatan Prestasi untuk operator. Hari ini 26 November 2026. Tabelnya
 * hanya prestasi tahun ajaran aktif, dibaca lewat PoinSiswa::queryCatatan.
 */
class CatatanPrestasiPageTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        Filament::setCurrentPanel('admin');
        $this->operator = User::factory()->operator()->create();
    }

    private function halaman(): Testable
    {
        return Livewire::test(CatatanPrestasi::class);
    }

    public function test_operator_and_super_admin_open_the_screen(): void
    {
        foreach ([$this->operator, User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get(CatatanPrestasi::getUrl())->assertOk()->assertSee('Catatan Prestasi');
        }
    }

    #[DataProvider('peranTanpaAkses')]
    public function test_other_roles_cannot_open_the_screen(?string $peran): void
    {
        $akun = User::factory()->create();

        if ($peran !== null) {
            $akun->assignRole($peran);
        }

        $this->actingAs($akun)->get(CatatanPrestasi::getUrl())->assertForbidden();
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function peranTanpaAkses(): array
    {
        return ['guru' => ['guru'], 'petugas presensi' => ['petugas_presensi'], 'perangkat presensi' => ['perangkat_presensi'], 'tanpa peran' => [null]];
    }

    public function test_a_teacher_cannot_mount_the_component_or_record_anything(): void
    {
        $this->actingAs($this->akunGuru());

        Livewire::test(CatatanPrestasi::class)->assertForbidden();
    }

    public function test_the_table_lists_active_year_achievements_with_their_columns(): void
    {
        $catatan = $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.5'), '2026-11-20', 'Juara lomba');
        $this->actingAs($this->operator);

        $this->halaman()
            ->assertCanSeeTableRecords([$catatan])
            ->assertTableColumnStateSet('siswa.user.name', $this->siswa->user->name, $catatan)
            ->assertTableColumnStateSet('rombel_nama', $this->rombel->nama, $catatan)
            ->assertTableColumnStateSet('butir', 'P.5 — Mengikuti kejuaraan tingkat Kabupaten Buton', $catatan)
            ->assertTableColumnStateSet('poin', 10, $catatan)
            ->assertTableColumnStateSet('pencatat.name', $this->pelaku->name, $catatan)
            ->assertTableColumnStateSet('status', 'Berlaku', $catatan);
    }

    public function test_the_table_leaves_out_other_years_and_violations_even_secret_ones_for_super_admin(): void
    {
        $prestasi = $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.1'), '2026-11-20', null);
        $lama = $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.2'), '2026-11-21', null);
        $lama->update(['tahun_ajaran_id' => TahunAjaran::factory()->create(['status_aktif' => false])->id]);
        $rahasia = $this->service()->catatPelanggaran($this->akunGuruBk(), $this->siswa, $this->aturan('I.B.1'), '2026-11-22', 'Rahasia');
        $biasa = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-22', null);
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->halaman()
            ->assertCanSeeTableRecords([$prestasi])
            ->assertCanNotSeeTableRecords([$lama, $rahasia, $biasa])
            ->assertDontSee('I.B.1')
            ->assertDontSee('Rahasia');
    }

    public function test_the_table_query_itself_never_contains_a_secret_row_for_super_admin(): void
    {
        $this->service()->catatPelanggaran($this->akunGuruBk(), $this->siswa, $this->aturan('I.B.1'), '2026-11-22', 'Rahasia');
        $this->actingAs(User::factory()->superAdmin()->create());

        $baris = $this->halaman()->instance()->getTableRecords();

        $this->assertCount(0, $baris);
        $this->assertSame(0, CatatanPoin::query()->where('jenis', JenisPoin::Prestasi->value)->where('rahasia', true)->count());
    }

    public function test_the_screen_has_no_export_action(): void
    {
        $this->actingAs($this->operator);

        $this->halaman()
            ->assertActionDoesNotExist('export')
            ->assertActionDoesNotExist(TestAction::make('export')->table()->bulk());
    }

    public function test_operator_records_an_achievement_and_the_row_appears(): void
    {
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction('catatPrestasi', ['siswa_id' => $this->siswa->id, 'aturan_poin_id' => $this->aturan('P.4')->id, 'tanggal' => '2026-11-25', 'keterangan' => 'Wakil sekolah'])
            ->assertHasNoFormErrors()
            ->assertNotified('Prestasi dicatat');

        $catatan = CatatanPoin::query()->where('jenis', 'prestasi')->sole();
        $this->assertSame([$this->siswa->id, 5, '2026-11-25', 'Wakil sekolah', $this->operator->id], [$catatan->siswa_id, $catatan->poin, $catatan->tanggal->toDateString(), $catatan->keterangan, $catatan->dicatat_oleh]);
        $this->assertSame(5, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_prestasi);
        $this->halaman()->assertCanSeeTableRecords([$catatan]);
    }

    public function test_the_record_form_defaults_the_date_to_today(): void
    {
        $this->actingAs($this->operator);

        $this->halaman()
            ->mountAction('catatPrestasi')
            ->assertActionDataSet(['tanggal' => '2026-11-26']);
    }

    public function test_a_future_date_is_shown_on_the_date_field_and_nothing_is_saved(): void
    {
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction('catatPrestasi', ['siswa_id' => $this->siswa->id, 'aturan_poin_id' => $this->aturan('P.1')->id, 'tanggal' => '2026-11-27'])
            ->assertHasFormErrors(['tanggal']);

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_a_violation_rule_cannot_be_recorded_as_an_achievement_from_this_screen(): void
    {
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction('catatPrestasi', ['siswa_id' => $this->siswa->id, 'aturan_poin_id' => $this->aturan('I.A.1')->id, 'tanggal' => '2026-11-25'])
            ->assertHasFormErrors(['aturan_poin_id']);

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_operator_cancels_an_achievement_with_a_reason(): void
    {
        $catatan = $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.1'), '2026-11-20', null);
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction(TestAction::make('batalkan')->table($catatan), ['alasan' => 'Salah siswa'])
            ->assertHasNoFormErrors()
            ->assertNotified('Catatan prestasi dibatalkan');

        $catatan = $catatan->fresh();
        $this->assertSame(['Salah siswa', $this->operator->id], [$catatan->alasan_batal, $catatan->dibatalkan_oleh]);
        $this->assertSame(0, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_prestasi);
        $this->halaman()
            ->assertTableColumnStateSet('status', 'Dibatalkan', $catatan)
            ->assertActionHidden(TestAction::make('batalkan')->table($catatan));
    }

    public function test_cancelling_without_a_reason_is_refused_on_the_reason_field(): void
    {
        $catatan = $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.1'), '2026-11-20', null);
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction(TestAction::make('batalkan')->table($catatan), ['alasan' => '   '])
            ->assertHasFormErrors(['alasan']);

        $this->assertNull($catatan->fresh()->dibatalkan_pada);
    }

    public function test_the_opening_balance_is_recorded_and_a_second_one_is_refused_with_a_message(): void
    {
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction('catatSaldoAwal', ['siswa_id' => $this->siswa->id, 'poin' => 25, 'keterangan' => 'Dari aplikasi lama'])
            ->assertHasNoFormErrors()
            ->assertNotified('Saldo awal dicatat');

        $saldo = CatatanPoin::query()->where('poin', 25)->sole();
        $this->assertSame('Dari aplikasi lama', $saldo->keterangan);
        $this->assertSame(25, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_pelanggaran);

        $this->halaman()
            ->callAction('catatSaldoAwal', ['siswa_id' => $this->siswa->id, 'poin' => 10, 'keterangan' => 'Lagi'])
            ->assertHasFormErrors(['poin']);

        $this->assertSame(1, CatatanPoin::query()->count());
        $this->assertSame(1, Activity::query()->where('event', 'saldo_awal_dicatat')->count());
    }

    #[DataProvider('saldoAwalTidakSah')]
    public function test_an_invalid_opening_balance_is_refused_on_its_field(mixed $poin, mixed $keterangan, string $field): void
    {
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction('catatSaldoAwal', ['siswa_id' => $this->siswa->id, 'poin' => $poin, 'keterangan' => $keterangan])
            ->assertHasFormErrors([$field]);

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    /**
     * @return array<string, array{mixed, mixed, string}>
     */
    public static function saldoAwalTidakSah(): array
    {
        return ['nol' => [0, 'Asal', 'poin'], 'seratus satu' => [101, 'Asal', 'poin'], 'tanpa keterangan' => [20, '', 'keterangan']];
    }

    #[DataProvider('poinSaldoAwalDiLuarRentang')]
    public function test_an_out_of_range_opening_balance_shows_the_same_message_as_the_service(mixed $poin): void
    {
        $this->actingAs($this->operator);

        $halaman = $this->halaman()
            ->callAction('catatSaldoAwal', ['siswa_id' => $this->siswa->id, 'poin' => $poin, 'keterangan' => 'Asal'])
            ->assertHasFormErrors(['poin']);

        $this->assertSame(
            ['Poin saldo awal harus bilangan bulat antara 1 dan 100.'],
            $halaman->errors()->get('mountedActions.0.data.poin'),
        );
        $this->assertSame(0, CatatanPoin::query()->count());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function poinSaldoAwalDiLuarRentang(): array
    {
        return ['nol' => [0], 'seratus satu' => [101], 'pecahan' => ['12,5'], 'huruf' => ['abc'], 'negatif' => [-3]];
    }

    public function test_the_opening_balance_action_needs_its_own_permission(): void
    {
        $hanyaPrestasi = User::factory()->create();
        $hanyaPrestasi->givePermissionTo('Create:CatatanPrestasi');
        $this->actingAs($hanyaPrestasi);

        $this->halaman()
            ->assertActionVisible('catatPrestasi')
            ->assertActionHidden('catatSaldoAwal');
    }

    public function test_cancelling_the_opening_balance_drops_the_follow_up_and_a_new_one_can_be_recorded(): void
    {
        $saldo = $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 60, 'Dari aplikasi lama');
        $tugas = TindakLanjutPoin::query()->where('siswa_id', $this->siswa->id)->where('tahap', TahapPoin::Tahap50->value)->sole();
        $this->assertSame(StatusTindakLanjut::Menunggu, $tugas->status);
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction('batalkanSaldoAwal', ['siswa_id' => $this->siswa->id, 'alasan' => 'Salah angka'])
            ->assertHasNoFormErrors()
            ->assertNotified('Saldo awal dibatalkan');

        $saldo = $saldo->fresh();
        $this->assertSame(['Salah angka', $this->operator->id], [$saldo->alasan_batal, $saldo->dibatalkan_oleh]);
        $this->assertNotNull($saldo->dibatalkan_pada);
        $this->assertSame(0, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_pelanggaran);
        $this->assertSame(StatusTindakLanjut::Gugur, $tugas->fresh()->status);

        $this->halaman()
            ->callAction('catatSaldoAwal', ['siswa_id' => $this->siswa->id, 'poin' => 6, 'keterangan' => 'Angka yang benar'])
            ->assertHasNoFormErrors()
            ->assertNotified('Saldo awal dicatat');

        $this->assertSame(6, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_pelanggaran);
    }

    public function test_the_cancel_modal_shows_the_active_opening_balance_of_the_chosen_student(): void
    {
        $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 35, 'Asal aplikasi lama');
        $this->actingAs($this->operator);

        $halaman = $this->halaman()->mountAction('batalkanSaldoAwal');
        $halaman->assertSchemaComponentHidden('saldoAwalAktif', 'mountedActionSchema0');

        $halaman->setActionData(['siswa_id' => $this->siswa->id])
            ->assertSchemaComponentVisible('saldoAwalAktif', 'mountedActionSchema0');

        $uraian = $halaman->instance()->getSchemaComponent('mountedActionSchema0.saldoAwalAktif')->getContent();
        $this->assertSame('Saldo awal aktif: 35 poin, dicatat 26 Nov 2026. Keterangan: Asal aplikasi lama', $uraian);
    }

    public function test_cancelling_the_opening_balance_without_a_reason_is_refused_on_the_reason_field(): void
    {
        $saldo = $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 60, 'Dari aplikasi lama');
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction('batalkanSaldoAwal', ['siswa_id' => $this->siswa->id, 'alasan' => '   '])
            ->assertHasFormErrors(['alasan']);

        $this->assertNull($saldo->fresh()->dibatalkan_pada);
        $this->assertSame(60, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->sole()->total_pelanggaran);
    }

    public function test_cancelling_the_opening_balance_is_written_to_the_activity_log(): void
    {
        $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 20, 'Dari aplikasi lama');
        $this->actingAs($this->operator);

        $this->halaman()->callAction('batalkanSaldoAwal', ['siswa_id' => $this->siswa->id, 'alasan' => 'Salah angka']);

        $log = Activity::query()->where('event', 'saldo_awal_dibatalkan')->sole();
        $this->assertSame($this->operator->id, $log->causer_id);
        $this->assertSame($this->siswa->id, $log->subject_id);
        $this->assertSame($this->siswa->getMorphClass(), $log->subject_type);
        $this->assertSame('Salah angka', $log->properties['alasan_batal']);
    }

    public function test_the_cancel_opening_balance_action_needs_the_opening_balance_permission(): void
    {
        $hanyaPrestasi = User::factory()->create();
        $hanyaPrestasi->givePermissionTo('Create:CatatanPrestasi');
        $this->actingAs($hanyaPrestasi);

        $this->halaman()
            ->assertActionVisible('catatPrestasi')
            ->assertActionHidden('batalkanSaldoAwal');
    }

    public function test_a_student_without_an_active_opening_balance_is_refused_on_the_student_field(): void
    {
        $this->actingAs($this->operator);

        $this->halaman()
            ->callAction('batalkanSaldoAwal', ['siswa_id' => $this->siswa->id, 'alasan' => 'Salah angka'])
            ->assertHasFormErrors(['siswa_id']);

        $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 20, 'Dari aplikasi lama');
        $this->halaman()->callAction('batalkanSaldoAwal', ['siswa_id' => $this->siswa->id, 'alasan' => 'Salah angka']);
        $this->halaman()
            ->callAction('batalkanSaldoAwal', ['siswa_id' => $this->siswa->id, 'alasan' => 'Lagi'])
            ->assertHasFormErrors(['siswa_id']);

        $this->assertSame(1, Activity::query()->where('event', 'saldo_awal_dibatalkan')->count());
    }
}
