<?php

namespace Tests\Feature\Filament\Resources\PresensiHarians;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Resources\PresensiHarians\Pages\ListPresensiHarians;
use App\Filament\Resources\PresensiHarians\PresensiHarianResource;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PresensiHarianResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $petugas;

    private Siswa $budi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-11-30';
        $pengaturan->save();
        $this->petugas = Ptk::factory()->create()->user;
        $this->petugas->assignRole(Peran::PetugasPresensi->value);
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->budi = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Santoso']))->create();
        PenempatanRombel::factory()->for($this->budi)->for(Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']))->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_petugas_sees_today_by_default_and_a_device_gets_403(): void
    {
        $hariIni = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01']);
        $kemarin = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-11-30']);

        $this->actingAs($this->petugas)->get(PresensiHarianResource::getUrl('index'))->assertOk()->assertSeeText('Presensi Harian');

        Livewire::test(ListPresensiHarians::class)
            ->assertCanSeeTableRecords([$hariIni])
            ->assertCanNotSeeTableRecords([$kemarin])
            ->assertTableColumnStateSet('orang', "Budi Santoso (NIS {$this->budi->nis})", $hariIni);

        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        $this->actingAs($perangkat)->get(PresensiHarianResource::getUrl('index'))->assertForbidden();
    }

    public function test_a_petugas_records_attendance_by_hand(): void
    {
        $this->actingAs($this->petugas);

        Livewire::test(ListPresensiHarians::class)
            ->callAction('manual', ['tanggal' => '2026-12-01', 'kelompok' => 'siswa', 'orang_id' => $this->budi->id, 'status' => 'hadir', 'jam_masuk' => '07:20'])
            ->assertHasNoFormErrors();

        $rekap = PresensiHarian::query()->sole();
        $this->assertSame([StatusPresensi::Hadir, '07:20:00', 5], [$rekap->status, $rekap->jam_masuk, $rekap->menit_terlambat]);
    }

    /**
     * Presensi manual boleh untuk siswa yang sudah lulus atau keluar
     * (tanggal sebelum tanggal keluarnya), jadi pencarian nama di form ini
     * juga menemukannya, dengan statusnya. Pencarian di layar kartu tetap
     * hanya siswa aktif.
     */
    public function test_pencarian_nama_presensi_manual_menemukan_siswa_yang_sudah_lulus(): void
    {
        $citra = Siswa::factory()->for(User::factory()->state(['name' => 'Citra Lestari']))->create(['status' => StatusSiswa::Lulus, 'tanggal_keluar' => '2026-11-20']);
        $this->actingAs($this->petugas);

        $halaman = Livewire::test(ListPresensiHarians::class)
            ->mountAction('manual')
            ->call('callSchemaComponentMethod', 'mountedActionSchema0.orang_id', 'getSearchResultsForJs', ['search' => 'Citra']);

        $this->assertSame([['label' => "Citra Lestari (NIS {$citra->nis}) — Lulus", 'value' => (string) $citra->id, 'isDisabled' => false]], $halaman->effects['returns'][0] ?? null);
        $this->assertSame([], app(KartuPresensiService::class)->cariPemegang(KelompokPresensi::Siswa, 'Citra'));
    }

    public function test_jam_masuk_manual_berisi_jam_sekolah_saat_form_dibuka(): void
    {
        $this->actingAs($this->petugas);

        Livewire::test(ListPresensiHarians::class)
            ->mountAction('manual')
            ->assertSchemaStateSet(['jam_masuk' => '10:00'], 'mountedActionSchema0');
    }

    public function test_a_rule_broken_in_the_service_shows_on_its_field(): void
    {
        $this->actingAs($this->petugas);

        Livewire::test(ListPresensiHarians::class)
            ->callAction('manual', ['tanggal' => '2026-12-02', 'kelompok' => 'siswa', 'orang_id' => $this->budi->id, 'status' => 'izin'])
            ->assertHasFormErrors(['tanggal']);
    }

    public function test_a_petugas_corrects_a_record_with_a_reason(): void
    {
        $this->actingAs($this->petugas);
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null]);

        Livewire::test(ListPresensiHarians::class)
            ->callAction(TestAction::make('koreksi')->table($rekap), ['status' => 'sakit', 'alasan' => 'Surat dokter'])
            ->assertHasNoFormErrors();

        $this->assertSame(StatusPresensi::Sakit, $rekap->refresh()->status);
    }

    public function test_koreksi_catatan_dari_permohonan_aktif_ditolak_dan_pesannya_tampil_di_layar(): void
    {
        $this->actingAs($this->petugas);
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Izin, 'jam_masuk' => null, 'menit_terlambat' => null]);
        $permohonan = PermohonanPresensi::factory()->create(['siswa_id' => $this->budi->id, 'tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01']);
        PermohonanPresensiHari::factory()->for($permohonan, 'permohonan')->create(['tanggal' => '2026-12-01', 'status' => StatusPermohonanHari::Diterapkan, 'presensi_harian_id' => $rekap->id]);

        Livewire::test(ListPresensiHarians::class)
            ->callAction(TestAction::make('koreksi')->table($rekap), ['status' => 'sakit', 'alasan' => 'Surat dokter'])
            ->assertHasFormErrors(['status' => "Catatan ini berasal dari Permohonan #{$permohonan->id}. Batalkan permohonannya lebih dulu; bila Anda tidak berwenang, hubungi operator."]);

        $this->assertSame(StatusPresensi::Izin, $rekap->refresh()->status);
    }

    public function test_presensi_manual_menawarkan_dispensasi_untuk_siswa_dan_dinas_luar_untuk_ptk(): void
    {
        $this->actingAs($this->petugas);
        $ptk = Ptk::factory()->create();

        Livewire::test(ListPresensiHarians::class)
            ->callAction('manual', ['tanggal' => '2026-12-01', 'kelompok' => 'siswa', 'orang_id' => $this->budi->id, 'status' => 'dinas_luar'])
            ->assertHasFormErrors(['status']);
        Livewire::test(ListPresensiHarians::class)
            ->callAction('manual', ['tanggal' => '2026-12-01', 'kelompok' => 'siswa', 'orang_id' => $this->budi->id, 'status' => 'dispensasi', 'keterangan' => 'Lomba debat'])
            ->assertHasNoFormErrors();
        Livewire::test(ListPresensiHarians::class)
            ->callAction('manual', ['tanggal' => '2026-12-01', 'kelompok' => 'ptk', 'orang_id' => $ptk->id, 'status' => 'dinas_luar', 'keterangan' => 'Pendamping lomba'])
            ->assertHasNoFormErrors();

        $this->assertSame(
            [[StatusPresensi::Dispensasi, 'Lomba debat'], [StatusPresensi::DinasLuar, 'Pendamping lomba']],
            PresensiHarian::query()->orderBy('id')->get()->map(fn (PresensiHarian $rekap): array => [$rekap->status, $rekap->keterangan])->all(),
        );
    }

    public function test_koreksi_hanya_menawarkan_status_kelompoknya_dan_mengubah_keterangan(): void
    {
        $this->actingAs($this->petugas);
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null, 'keterangan' => 'Tanpa kabar']);

        Livewire::test(ListPresensiHarians::class)
            ->mountAction(TestAction::make('koreksi')->table($rekap))
            ->assertActionDataSet(['keterangan' => 'Tanpa kabar'])
            ->setActionData(['status' => 'dinas_luar', 'alasan' => 'Surat tugas'])
            ->callMountedAction()
            ->assertHasFormErrors(['status']);
        Livewire::test(ListPresensiHarians::class)
            ->callAction(TestAction::make('koreksi')->table($rekap), ['status' => 'dispensasi', 'keterangan' => 'Lomba debat', 'alasan' => 'Surat tugas'])
            ->assertHasNoFormErrors();

        $rekap->refresh();
        $this->assertSame([StatusPresensi::Dispensasi, 'Lomba debat'], [$rekap->status, $rekap->keterangan]);
    }

    public function test_a_correction_without_a_reason_shows_on_the_reason_field(): void
    {
        $this->actingAs($this->petugas);
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01']);

        Livewire::test(ListPresensiHarians::class)
            ->callAction(TestAction::make('koreksi')->table($rekap), ['status' => 'sakit', 'alasan' => ''])
            ->assertHasFormErrors(['alasan']);

        $this->assertSame(StatusPresensi::Hadir, $rekap->refresh()->status);
    }
}
