<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Filament\Pages\KelolaJadwalJamPelajaran;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Today is Monday 2026-12-07 at 06:30 WIB; the 8th is a Tuesday, the 11th a
 * Friday, the 14th a Monday.
 */
class JadwalJamPelajaranPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * Batas query satu pembaruan form jadwal mingguan yang menampilkan
     * peringatan jam roster yang hilang.
     *
     * Riwayat angka, supaya yang menaikkan berikutnya tahu apa yang sudah
     * dijelaskan:
     * - 60: semula; terukur 57 sesudah peringatan disimpan per isian.
     * - 70: peringatan juga membaca tanggal libur dan periode khusus, 2 query
     *   per pembaruan isian (JamPelajaran::tanggalBukanMingguan). Test ini
     *   mengisi 4 isian, jadi terukur 57 + 8 = 65.
     */
    private const int BATAS_QUERY_JADWAL = 70;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        config(['app.timezone' => 'Asia/Jakarta']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        $this->operator = User::factory()->operator()->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_super_admin_and_operator_open_the_page(): void
    {
        foreach ([User::factory()->superAdmin()->create(), $this->operator] as $user) {
            $this->actingAs($user)
                ->get(KelolaJadwalJamPelajaran::getUrl())
                ->assertOk()
                ->assertSeeText('Jadwal Jam Pelajaran');
        }
    }

    /**
     * @return array<string, array{Peran|null}>
     */
    public static function bukanPengelola(): array
    {
        return [
            'petugas presensi' => [Peran::PetugasPresensi],
            'perangkat presensi' => [Peran::PerangkatPresensi],
            'tanpa role' => [null],
        ];
    }

    #[DataProvider('bukanPengelola')]
    public function test_other_roles_get_403(?Peran $peran): void
    {
        $user = User::factory()->create();

        if ($peran !== null) {
            $user->assignRole($peran->value);
        }

        $this->actingAs($user)
            ->get(KelolaJadwalJamPelajaran::getUrl())
            ->assertForbidden();
    }

    public function test_the_list_shows_each_version_with_its_pattern_and_status(): void
    {
        $this->actingAs($this->operator);
        $lama = $this->versi(Hari::Senin, '2026-11-02', $this->pola('Lama', '07:00'));
        $berlaku = $this->versi(Hari::Senin, '2026-11-30', $this->pola('Senin', '07:00'));
        $terjadwal = $this->versi(Hari::Senin, '2026-12-14', null);

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->assertCanSeeTableRecords([$lama, $berlaku, $terjadwal], inOrder: true)
            ->assertTableColumnFormattedStateSet('pola', 'Lama', $lama)
            ->assertTableColumnFormattedStateSet('pola', 'Tidak ada pelajaran', $terjadwal)
            ->assertTableColumnFormattedStateSet('status', 'Sudah lewat', $lama)
            ->assertTableColumnFormattedStateSet('status', 'Berlaku', $berlaku)
            ->assertTableColumnFormattedStateSet('status', 'Terjadwal', $terjadwal)
            ->assertActionHidden(TestAction::make('ubah')->table($lama))
            ->assertActionVisible(TestAction::make('ubah')->table($berlaku))
            ->assertActionHidden(TestAction::make('batalkan')->table($berlaku))
            ->assertActionVisible(TestAction::make('batalkan')->table($terjadwal));
    }

    public function test_operator_schedules_a_pattern_for_a_day_through_the_service(): void
    {
        $this->actingAs($this->operator);
        $reguler = $this->pola('Reguler', '07:15');

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->callAction('aturJadwal', ['hari' => '2', 'berlaku_mulai' => '2026-12-08', 'ada_pelajaran' => true, 'pola_jam_id' => $reguler->getKey()])
            ->assertHasNoFormErrors()
            ->assertNotified('Jam pelajaran Selasa dijadwalkan mulai 2026-12-08');

        $versi = PolaJamMingguan::query()->sole();
        $this->assertSame([Hari::Selasa, '2026-12-08', $reguler->getKey()], [$versi->hari, $versi->berlaku_mulai->toDateString(), $versi->pola_jam_id]);
    }

    /**
     * Pesan bawaan untuk pilihan apa pun yang hilang dari daftar (di sini
     * pola jam yang dihapus pengguna lain selagi form terbuka).
     */
    public function test_pola_jam_yang_dihapus_saat_form_terbuka_memberi_pesan_bawaan_pilihan(): void
    {
        $this->actingAs($this->operator);
        $reguler = $this->pola('Reguler', '07:15');

        $halaman = Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction('aturJadwal')
            ->fillForm(['hari' => '2', 'berlaku_mulai' => '2026-12-08', 'ada_pelajaran' => true, 'pola_jam_id' => $reguler->getKey()]);
        app(PolaJamService::class)->hapus($this->operator, $reguler);
        $halaman->callMountedAction();

        $this->assertSame(['Pilihan ini baru saja berubah atau dihapus. Muat ulang halaman, lalu pilih lagi.'], $halaman->errors()->get('mountedActions.0.data.pola_jam_id'));
        $this->assertSame(0, PolaJamMingguan::query()->count());
    }

    public function test_atur_jadwal_starts_on_the_first_day_that_has_no_schedule_yet(): void
    {
        $this->actingAs($this->operator);
        $this->versi(Hari::Senin, '2026-11-02', $this->pola('Senin', '07:00'));
        $this->versi(Hari::Selasa, '2026-12-14', null);

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction('aturJadwal')
            ->assertSchemaStateSet(['hari' => Hari::Rabu->value]);
    }

    public function test_atur_jadwal_chooses_no_day_when_every_day_has_a_schedule(): void
    {
        $this->actingAs($this->operator);

        foreach (Hari::cases() as $hari) {
            $this->versi($hari, '2026-11-02', null);
        }

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction('aturJadwal')
            ->assertSchemaStateSet(['hari' => null]);
    }

    public function test_the_date_helper_speaks_of_scheduled_schedules(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction('aturJadwal')
            ->assertMountedActionModalSee('Mengisi tanggal jadwal yang sudah dijadwalkan mengubah jadwal itu.')
            ->assertMountedActionModalDontSee('versi terjadwal');
    }

    public function test_no_lessons_is_chosen_by_switching_lessons_off(): void
    {
        $this->actingAs($this->operator);
        $this->versi(Hari::Sabtu, '2026-11-02', $this->pola('Reguler', '07:15'));

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->callAction('aturJadwal', ['hari' => '6', 'berlaku_mulai' => '2026-12-12', 'ada_pelajaran' => false, 'pola_jam_id' => null])
            ->assertHasNoFormErrors();

        $this->assertNull(PolaJamMingguan::query()->whereDate('berlaku_mulai', '2026-12-12')->sole()->pola_jam_id);
    }

    public function test_a_refused_date_is_shown_on_its_field(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction('aturJadwal')
            ->setActionData(['hari' => '2', 'ada_pelajaran' => true, 'pola_jam_id' => $this->pola('Reguler', '07:15')->getKey()])
            ->setActionData(['berlaku_mulai' => '2026-12-06'])
            ->callMountedAction()
            ->assertHasFormErrors(['berlaku_mulai'])
            ->assertNotNotified();

        $this->assertSame(0, PolaJamMingguan::query()->count());
    }

    public function test_changing_a_row_keeps_its_day(): void
    {
        $this->actingAs($this->operator);
        $berlaku = $this->versi(Hari::Jumat, '2026-11-06', $this->pola('Jumat', '06:45'));
        $ramping = $this->pola('Jumat Ramping', '06:45');

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction(TestAction::make('ubah')->table($berlaku))
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-07', 'ada_pelajaran' => true, 'pola_jam_id' => $berlaku->pola_jam_id])
            ->setActionData(['berlaku_mulai' => '2026-12-11', 'pola_jam_id' => $ramping->getKey()])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $baru = PolaJamMingguan::query()->whereDate('berlaku_mulai', '2026-12-11')->sole();
        $this->assertSame([Hari::Jumat, $ramping->getKey()], [$baru->hari, $baru->pola_jam_id]);
    }

    /**
     * Ubah on a scheduled row starts from that row's own date, so saving
     * changes that version instead of adding an earlier one.
     */
    public function test_changing_a_scheduled_row_changes_that_version(): void
    {
        $this->actingAs($this->operator);
        $this->versi(Hari::Senin, '2026-11-02', $this->pola('Senin', '07:00'));
        $terjadwal = $this->versi(Hari::Senin, '2026-12-14', $this->pola('Reguler', '07:15'));
        $lain = $this->pola('Lain', '07:30');

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction(TestAction::make('ubah')->table($terjadwal))
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-14'])
            ->setActionData(['pola_jam_id' => $lain->getKey()])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(2, PolaJamMingguan::query()->count());
        $this->assertSame($lain->getKey(), $terjadwal->fresh()->pola_jam_id);
    }

    /**
     * 06:30, before today's first slot (07:00): the version dated today has
     * not started, so it is Terjadwal and may be cancelled, and the one it
     * replaces is still Berlaku.
     */
    public function test_a_version_dated_today_before_the_first_slot_is_still_scheduled(): void
    {
        $this->actingAs($this->operator);
        $lama = $this->versi(Hari::Senin, '2026-11-02', $this->pola('Senin', '07:00'));
        $hariIni = $this->versi(Hari::Senin, '2026-12-07', $this->pola('Reguler', '07:15'));

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->assertTableColumnFormattedStateSet('status', 'Berlaku', $lama)
            ->assertTableColumnFormattedStateSet('status', 'Terjadwal', $hariIni)
            ->assertActionVisible(TestAction::make('batalkan')->table($hariIni));
    }

    /**
     * Saturday 2026-12-05 10:26 WITA, no lessons today. Choosing Saturday
     * and a pattern whose first slot has passed moves the date to tomorrow,
     * the earliest date that change may take; saving then succeeds.
     */
    public function test_scheduling_moves_the_date_to_the_earliest_one_for_the_chosen_day_and_pattern(): void
    {
        $this->bekukanSabtuPagi();
        $this->actingAs($this->operator);
        $reguler = $this->pola('Reguler', '07:15');

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction('aturJadwal')
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-05'])
            ->setActionData(['hari' => '6', 'ada_pelajaran' => true, 'pola_jam_id' => $reguler->getKey()])
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-06'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('2026-12-06', PolaJamMingguan::query()->sole()->berlaku_mulai->toDateString());
    }

    public function test_changing_a_row_starts_from_the_earliest_date_for_its_day_and_pattern(): void
    {
        $this->bekukanSabtuPagi();
        $this->actingAs($this->operator);
        $sabtu = $this->versi(Hari::Sabtu, '2026-11-07', null);
        $reguler = $this->pola('Reguler', '07:15');

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction(TestAction::make('ubah')->table($sabtu))
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-05', 'ada_pelajaran' => false])
            ->setActionData(['ada_pelajaran' => true, 'pola_jam_id' => $reguler->getKey()])
            ->assertActionDataSet(['berlaku_mulai' => '2026-12-06'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame($reguler->getKey(), PolaJamMingguan::query()->whereDate('berlaku_mulai', '2026-12-06')->sole()->pola_jam_id);
    }

    public function test_a_scheduled_version_is_cancelled(): void
    {
        $this->actingAs($this->operator);
        $terjadwal = $this->versi(Hari::Senin, '2026-12-14', null);

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->callAction(TestAction::make('batalkan')->table($terjadwal))
            ->assertNotified('Jadwal jam pelajaran Senin mulai 2026-12-14 dibatalkan');

        $this->assertNull($terjadwal->fresh());
    }

    public function test_roster_hours_a_cancellation_drops_are_shown_and_must_be_confirmed(): void
    {
        $this->actingAs($this->operator);
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $penugasan = PenugasanMengajar::factory()->create([
            'semester_id' => $ganjil->id,
            'rombel_id' => $xa->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika'])->id,
        ]);
        $terjadwal = $this->versi(Hari::Senin, '2026-12-14', $this->pola('Satu jam', '07:15'));
        $versi = VersiRoster::factory()->terbit('2026-12-14')->create(['semester_id' => $ganjil->id]);
        EntriRoster::factory()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::Senin, 'jam_ke' => 1, 'penugasan_mengajar_id' => $penugasan->id]);

        $halaman = Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction(TestAction::make('batalkan')->table($terjadwal))
            ->assertMountedActionModalSee('Roster: Senin jam ke-1 (X-A Matematika) tidak ada mulai 2026-12-14.')
            ->callMountedAction()
            ->assertHasFormErrors(['konfirmasi']);

        $this->assertNotNull($terjadwal->fresh());

        $halaman->setActionData(['konfirmasi' => true])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Jadwal jam pelajaran Senin mulai 2026-12-14 dibatalkan');

        $this->assertNull($terjadwal->fresh());
    }

    public function test_looking_at_a_date_shows_its_lessons_with_their_number(): void
    {
        $this->actingAs($this->operator);
        $jumat = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Jumat', 'slot' => [
            ['jenis' => 'apel', 'mulai' => '06:45', 'selesai' => '07:00'],
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
        ]]);
        $this->versi(Hari::Jumat, '2026-11-06', $jumat);

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->callAction('lihatTanggal', ['tanggal' => '2026-12-11'])
            ->assertSeeText('Jumat, 11 Desember 2026: pola Jumat, 2 jam pelajaran')
            ->assertSeeText('Apel 06.45–07.00')
            ->assertSeeText('Jam ke-1 07.00–07.45')
            ->assertSeeText('Jam ke-2 07.45–08.30');
    }

    public function test_looking_at_a_holiday_names_the_holiday(): void
    {
        $this->actingAs($this->operator);
        $this->versi(Hari::Jumat, '2026-11-06', $this->pola('Jumat', '06:45'));
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-11', 'tanggal_selesai' => '2026-12-11', 'kelompok' => null]);

        Livewire::test(KelolaJadwalJamPelajaran::class)
            ->callAction('lihatTanggal', ['tanggal' => '2026-12-11'])
            ->assertSeeText('Jumat, 11 Desember 2026: libur (Hari Guru), tidak ada pelajaran');
    }

    /**
     * shield:generate would otherwise make a page permission for it; access
     * follows PolaJamMingguanPolicy.
     */
    public function test_the_page_is_excluded_from_shield(): void
    {
        $this->assertContains(KelolaJadwalJamPelajaran::class, config('filament-shield.pages.exclude'));
    }

    public function test_roster_hours_a_new_pattern_drops_are_shown_and_must_be_confirmed(): void
    {
        $this->actingAs($this->operator);
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $penugasan = PenugasanMengajar::factory()->create([
            'semester_id' => $ganjil->id,
            'rombel_id' => $xa->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika'])->id,
        ]);
        $versi = VersiRoster::factory()->terbit('2026-12-07')->create(['semester_id' => $ganjil->id]);
        EntriRoster::factory()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::Senin, 'jam_ke' => 2, 'penugasan_mengajar_id' => $penugasan->id]);
        $satuJam = $this->pola('Satu jam', '07:15');

        $halaman = Livewire::test(KelolaJadwalJamPelajaran::class)
            ->mountAction('aturJadwal')
            ->setActionData(['hari' => '1', 'berlaku_mulai' => '2026-12-14', 'ada_pelajaran' => true, 'pola_jam_id' => $satuJam->getKey()])
            ->assertMountedActionModalSee('Roster: Senin jam ke-2 (X-A Matematika) tidak ada mulai 2026-12-14.')
            ->callMountedAction()
            ->assertHasFormErrors(['konfirmasi']);

        $this->assertSame(0, PolaJamMingguan::query()->count());

        $halaman->setActionData(['konfirmasi' => true])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame($satuJam->getKey(), PolaJamMingguan::query()->sole()->pola_jam_id);
    }

    /**
     * Peringatan jam roster yang hilang dihitung sekali per pembaruan form,
     * berapa pun isi roster: jumlah query pembaruan itu punya batas atas
     * tetap.
     */
    public function test_the_lost_roster_hours_warning_reads_the_roster_with_a_fixed_number_of_queries(): void
    {
        $this->actingAs($this->operator);
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $versi = VersiRoster::factory()->terbit('2026-12-07')->create(['semester_id' => $ganjil->id]);

        foreach (range(1, 20) as $nomor) {
            $penugasan = PenugasanMengajar::factory()->create([
                'semester_id' => $ganjil->id,
                'rombel_id' => $xa->id,
                'mata_pelajaran_id' => MataPelajaran::factory()->create(['kode' => "M{$nomor}", 'nama' => "Mapel {$nomor}"])->id,
            ]);
            EntriRoster::factory()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::from(intdiv($nomor - 1, 5) + 1), 'jam_ke' => ($nomor - 1) % 5 + 1, 'penugasan_mengajar_id' => $penugasan->id]);
        }

        $satuJam = $this->pola('Satu jam', '07:15');
        $halaman = Livewire::test(KelolaJadwalJamPelajaran::class)->mountAction('aturJadwal');

        $jumlah = $this->jumlahQuery(fn () => $halaman->setActionData(['hari' => '1', 'berlaku_mulai' => '2026-12-14', 'ada_pelajaran' => true, 'pola_jam_id' => $satuJam->getKey()]));

        $this->assertLessThanOrEqual(self::BATAS_QUERY_JADWAL, $jumlah, "{$jumlah} query");
        $halaman->assertMountedActionModalSee('Roster: Senin jam ke-2, ke-3, ke-4, dan ke-5 (X-A Mapel 2, X-A Mapel 3, X-A Mapel 4, dan X-A Mapel 5) tidak ada mulai 2026-12-14.');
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

    private function bekukanSabtuPagi(): void
    {
        config(['app.timezone' => 'Asia/Makassar']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:26:00', 'Asia/Makassar'));
    }

    private function pola(string $nama, string $mulai): PolaJam
    {
        $selesai = CarbonImmutable::parse("2026-12-07 {$mulai}")->addMinutes(45)->format('H:i');

        return app(PolaJamService::class)->buat($this->operator, ['nama' => $nama, 'slot' => [['jenis' => 'pelajaran', 'mulai' => $mulai, 'selesai' => $selesai]]]);
    }

    private function versi(Hari $hari, string $berlakuMulai, ?PolaJam $pola): PolaJamMingguan
    {
        return PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => $berlakuMulai, 'pola_jam_id' => $pola?->getKey()]);
    }
}
