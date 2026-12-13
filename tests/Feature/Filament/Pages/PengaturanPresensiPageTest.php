<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\PoinOtomatisAktif;
use App\Domains\Attendance\Services\WaktuPresensiService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KecocokanHariSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Filament\Pages\KelolaPengaturanPresensi;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PengaturanPresensiPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        Semester::factory()->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
    }

    public function test_operator_opens_the_page_and_sees_the_week_of_each_group(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get(KelolaPengaturanPresensi::getUrl())
            ->assertOk()
            ->assertSeeText('Pengaturan Presensi');

        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertCanSeeTableRecords(WaktuPresensi::query()->get())
            ->assertCountTableRecords(14);
    }

    public function test_peringatan_hari_pelajaran_yang_tidak_cocok_dengan_hari_gerbang_siswa(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertDontSeeText('Hari pelajaran dan hari gerbang siswa tidak cocok');

        $this->app->instance(KecocokanHariSekolah::class, new class implements KecocokanHariSekolah
        {
            public function ketidakcocokan(): array
            {
                return ['Sabtu: ada pelajaran, tetapi tidak ada jam gerbang siswa.'];
            }
        });

        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertSeeText('Hari pelajaran dan hari gerbang siswa tidak cocok')
            ->assertSeeText('Sabtu: ada pelajaran, tetapi tidak ada jam gerbang siswa.');
    }

    public function test_a_user_without_role_gets_403(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(KelolaPengaturanPresensi::getUrl())
            ->assertForbidden();
    }

    public function test_operator_schedules_new_times_for_a_day_from_a_date(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());
        $senin = $this->siswaSenin();

        Livewire::test(KelolaPengaturanPresensi::class)
            ->mountAction(TestAction::make('ubah')->table($senin))
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-07']);

        $halaman = Livewire::test(KelolaPengaturanPresensi::class)
            ->callAction(TestAction::make('ubah')->table($senin), ['hari_sekolah' => true, 'mulai_masuk' => '06:30', 'batas_masuk' => '07:00', 'mulai_pulang' => '13:30', 'batas_pulang' => '16:00', 'berlaku_mulai' => '2026-12-07'])
            ->assertHasNoFormErrors();

        $baru = WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Senin->value)->whereNotNull('berlaku_mulai')->sole();
        $this->assertSame(['06:30:00', '07:00:00', '13:30:00', '16:00:00'], array_values($baru->only(['mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang'])));
        $this->assertSame('07:15:00', $senin->refresh()->batas_masuk);
        $halaman->assertCountTableRecords(15)
            ->assertTableColumnFormattedStateSet('berlaku_mulai', 'Sejak awal', $senin)
            ->assertTableColumnFormattedStateSet('status', 'Berlaku', $senin)
            ->assertTableColumnFormattedStateSet('status', 'Terjadwal', $baru)
            ->assertActionHidden(TestAction::make('batalkan')->table($senin))
            ->callAction(TestAction::make('batalkan')->table($baru));

        $this->assertNull(WaktuPresensi::query()->find($baru->id));
        CarbonImmutable::setTestNow();
    }

    /**
     * Ubah on a scheduled row starts from that row's own date, so saving
     * changes that version instead of adding an earlier one.
     */
    public function test_changing_a_scheduled_row_changes_that_version(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());
        $terjadwal = WaktuPresensi::query()->create(['kelompok' => 'siswa', 'hari' => Hari::Senin->value, 'berlaku_mulai' => '2026-12-07', 'hari_sekolah' => true, 'mulai_masuk' => '06:30:00', 'batas_masuk' => '07:00:00', 'mulai_pulang' => '13:30:00', 'batas_pulang' => '16:00:00']);

        Livewire::test(KelolaPengaturanPresensi::class)
            ->mountAction(TestAction::make('ubah')->table($terjadwal))
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-07'])
            ->setActionData(['batas_masuk' => '07:10'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(15, WaktuPresensi::query()->count());
        $this->assertSame('07:10:00', $terjadwal->fresh()->batas_masuk);
        CarbonImmutable::setTestNow();
    }

    /**
     * The version was cancelled in another window while this one had the
     * confirmation open: Filament reads the row again before the action
     * runs, finds it gone, and closes the dialog without a message; the
     * list no longer shows the version. Nothing else is removed.
     */
    public function test_cancelling_a_version_cancelled_meanwhile_closes_the_dialog_without_a_message(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());
        $senin = $this->siswaSenin();
        $baru = WaktuPresensi::query()->create(['kelompok' => 'siswa', 'hari' => Hari::Senin->value, 'berlaku_mulai' => '2026-12-07', 'hari_sekolah' => true, 'mulai_masuk' => '06:30:00', 'batas_masuk' => '07:00:00', 'mulai_pulang' => '13:30:00', 'batas_pulang' => '16:00:00']);

        $halaman = Livewire::test(KelolaPengaturanPresensi::class)
            ->mountAction(TestAction::make('batalkan')->table($baru))
            ->assertActionMounted(TestAction::make('batalkan')->table($baru));

        app(WaktuPresensiService::class)->batalkan($baru);

        $halaman->callMountedAction()
            ->assertActionNotMounted(TestAction::make('batalkan')->table($baru))
            ->assertNotNotified()
            ->assertCountTableRecords(14);
        $this->assertNotNull($senin->fresh());
        CarbonImmutable::setTestNow();
    }

    /**
     * Tuesday 05:00, before arrival opens: a version for today is in force at
     * once, and the list shows it as Berlaku (and the old one as Lama) right
     * after saving, in the same request.
     */
    public function test_a_version_saved_for_today_shows_as_in_force_at_once(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());
        $selasa = WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Selasa->value)->sole();

        $halaman = Livewire::test(KelolaPengaturanPresensi::class)
            ->callAction(TestAction::make('ubah')->table($selasa), ['hari_sekolah' => true, 'mulai_masuk' => '06:30', 'batas_masuk' => '07:30', 'mulai_pulang' => '14:00', 'batas_pulang' => '17:00', 'berlaku_mulai' => '2026-12-01'])
            ->assertHasNoFormErrors();

        $baru = WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Selasa->value)->whereNotNull('berlaku_mulai')->sole();
        $halaman->assertTableColumnFormattedStateSet('status', 'Berlaku', $baru)
            ->assertTableColumnFormattedStateSet('status', 'Sudah lewat', $selasa);
        CarbonImmutable::setTestNow();
    }

    /**
     * Tanggal bawaan Ubah adalah tanggal pertama yang jatuh pada hari itu,
     * mulai dari tanggal paling awal yang boleh
     * (JadwalPresensi::tanggalBerlakuTerawalUntuk). Selasa 05.00: Selasa
     * masih hari ini, Senin menjadi Senin depan. Selasa 10.00: Selasa
     * menjadi Selasa depan.
     */
    public function test_tanggal_bawaan_ubah_adalah_hari_itu_yang_paling_awal_boleh(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());
        $selasa = WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Selasa->value)->sole();

        Livewire::test(KelolaPengaturanPresensi::class)
            ->mountAction(TestAction::make('ubah')->table($selasa))
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-01']);
        Livewire::test(KelolaPengaturanPresensi::class)
            ->mountAction(TestAction::make('ubah')->table($this->siswaSenin()))
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-07']);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
        Livewire::test(KelolaPengaturanPresensi::class)
            ->mountAction(TestAction::make('ubah')->table($selasa))
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-08']);
        CarbonImmutable::setTestNow();
    }

    /**
     * Versi Selasa bertanggal hari ini: tombol Batalkan tampil sebelum
     * presensi siswa dibuka (06.00) dan hilang sesudahnya.
     */
    public function test_batalkan_versi_hari_ini_tampil_sebelum_presensi_dibuka(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());
        $hariIni = WaktuPresensi::query()->create(['kelompok' => 'siswa', 'hari' => Hari::Selasa->value, 'berlaku_mulai' => '2026-12-01', 'hari_sekolah' => true, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:30:00', 'mulai_pulang' => '14:00:00', 'batas_pulang' => '17:00:00']);

        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertTableColumnFormattedStateSet('status', 'Berlaku', $hariIni)
            ->assertActionVisible(TestAction::make('batalkan')->table($hariIni));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 06:00:00', 'Asia/Makassar'));
        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertActionHidden(TestAction::make('batalkan')->table($hariIni));
        CarbonImmutable::setTestNow();
    }

    /**
     * Dialog Batalkan menyebut akibatnya: versi bertanggal hari ini membuat
     * hari ini kembali ke waktu sebelumnya; versi terjadwal tidak mengubah
     * waktu yang berlaku sekarang.
     */
    public function test_teks_dialog_batalkan_mengikuti_tanggal_versi(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());
        $hariIni = WaktuPresensi::query()->create(['kelompok' => 'siswa', 'hari' => Hari::Selasa->value, 'berlaku_mulai' => '2026-12-01', 'hari_sekolah' => true, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:30:00', 'mulai_pulang' => '14:00:00', 'batas_pulang' => '17:00:00']);
        $terjadwal = WaktuPresensi::query()->create(['kelompok' => 'siswa', 'hari' => Hari::Rabu->value, 'berlaku_mulai' => '2026-12-09', 'hari_sekolah' => true, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:30:00', 'mulai_pulang' => '14:00:00', 'batas_pulang' => '17:00:00']);

        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertActionExists(TestAction::make('batalkan')->table($hariIni), fn (Action $action): bool => $action->getModalDescription() === 'Versi ini berlaku mulai hari ini. Kalau dibatalkan, hari ini kembali memakai waktu sebelumnya.')
            ->assertActionExists(TestAction::make('batalkan')->table($terjadwal), fn (Action $action): bool => $action->getModalDescription() === 'Versi terjadwal ini dihapus; waktu yang berlaku sekarang tetap dipakai.');
        CarbonImmutable::setTestNow();
    }

    public function test_a_rule_broken_in_the_service_shows_on_its_field(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $senin = $this->siswaSenin();

        Livewire::test(KelolaPengaturanPresensi::class)
            ->callAction(TestAction::make('ubah')->table($senin), ['hari_sekolah' => true, 'mulai_masuk' => '07:00', 'batas_masuk' => '06:00', 'mulai_pulang' => '13:30', 'batas_pulang' => '16:00', 'berlaku_mulai' => '2099-01-05'])
            ->assertHasFormErrors(['batas_masuk']);

        $this->assertSame('07:15:00', $senin->refresh()->batas_masuk);
    }

    public function test_operator_menyimpan_tanggal_mulai_tanpa_isian_format_rfid(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-29 10:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(KelolaPengaturanPresensi::class)
            ->callAction('ubahPengaturan', ['mulai_berlaku' => '2026-12-01'])
            ->assertHasNoFormErrors();

        app()->forgetInstance(PengaturanPresensi::class);
        $this->assertSame('2026-12-01', app(PengaturanPresensi::class)->mulai_berlaku);
        CarbonImmutable::setTestNow();
    }

    public function test_layar_pengaturan_tidak_lagi_menampilkan_format_rfid_dan_kartu_uji(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertDontSee('Pembaca RFID')
            ->mountAction('ubahPengaturan')
            ->assertSchemaComponentExists('mulai_berlaku', 'mountedActionSchema0')
            ->assertSchemaComponentDoesNotExist('format_rfid', 'mountedActionSchema0')
            ->assertSchemaComponentDoesNotExist('kartu_uji', 'mountedActionSchema0');
    }

    public function test_operator_mengisi_jurnal_mulai_berlaku(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-29 10:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertSee('Jurnal mengajar berlaku mulai: belum ditetapkan')
            ->callAction('ubahPengaturan', ['mulai_berlaku' => null, 'jurnal_mulai_berlaku' => '2026-12-01'])
            ->assertHasNoFormErrors();

        app()->forgetInstance(PengaturanPresensi::class);
        $this->assertSame('2026-12-01', app(PengaturanPresensi::class)->jurnal_mulai_berlaku);

        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertSee('Jurnal mengajar berlaku mulai: 1 Desember 2026')
            ->mountAction('ubahPengaturan')
            ->assertSchemaStateSet(['jurnal_mulai_berlaku' => '2026-12-01'], 'mountedActionSchema0');
        CarbonImmutable::setTestNow();
    }

    public function test_operator_mengisi_poin_mulai_berlaku(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-29 10:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertSee('Poin otomatis berlaku mulai: belum ditetapkan')
            ->mountAction('ubahPengaturan')
            ->assertSchemaComponentExists('poin_mulai_berlaku', 'mountedActionSchema0', checkComponentUsing: fn (DatePicker $kolom): bool => $kolom->getLabel() === 'Poin otomatis berlaku mulai');

        Livewire::test(KelolaPengaturanPresensi::class)
            ->callAction('ubahPengaturan', ['mulai_berlaku' => null, 'jurnal_mulai_berlaku' => null, 'poin_mulai_berlaku' => '2026-12-01'])
            ->assertHasNoFormErrors();

        app()->forgetInstance(PengaturanPresensi::class);
        $this->assertSame('2026-12-01', app(PengaturanPresensi::class)->poin_mulai_berlaku);

        Livewire::test(KelolaPengaturanPresensi::class)
            ->assertSee('Poin otomatis berlaku mulai: 1 Desember 2026')
            ->mountAction('ubahPengaturan')
            ->assertSchemaStateSet(['poin_mulai_berlaku' => '2026-12-01'], 'mountedActionSchema0');
        CarbonImmutable::setTestNow();
    }

    public function test_memajukan_poin_mulai_berlaku_dengan_catatan_aktif_menampilkan_galat_di_kolomnya(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-29 10:00:00', 'Asia/Makassar'));
        $this->actingAs(User::factory()->operator()->create());
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->poin_mulai_berlaku = '2026-11-02';
        $pengaturan->save();
        $this->app->instance(PoinOtomatisAktif::class, new class implements PoinOtomatisAktif
        {
            public function sebelum(string $tanggal): array
            {
                return ['jumlah' => 3, 'terawal' => '2026-11-24'];
            }
        });

        $halaman = Livewire::test(KelolaPengaturanPresensi::class)
            ->callAction('ubahPengaturan', ['mulai_berlaku' => null, 'jurnal_mulai_berlaku' => null, 'poin_mulai_berlaku' => '2026-12-05'])
            ->assertHasFormErrors(['poin_mulai_berlaku']);

        $this->assertSame(
            ['Masih ada 3 catatan poin otomatis aktif sebelum 2026-12-05. Batalkan dulu dengan: php artisan simas:hitung-ulang-poin --dari=2026-11-24 --sampai=2026-11-29 --mulai-berlaku=2026-12-05'],
            $halaman->errors()->get('mountedActions.0.data.poin_mulai_berlaku'),
        );

        app()->forgetInstance(PengaturanPresensi::class);
        $this->assertSame('2026-11-02', app(PengaturanPresensi::class)->poin_mulai_berlaku);
        CarbonImmutable::setTestNow();
    }

    private function siswaSenin(): WaktuPresensi
    {
        return WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Senin->value)->sole();
    }
}
