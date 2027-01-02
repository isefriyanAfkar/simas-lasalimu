<?php

namespace Tests\Feature\Filament\Resources\PermohonanPresensis;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Enums\PemeriksaanPermohonan;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Siswa;
use App\Filament\Resources\PermohonanPresensis\Pages\ListPermohonanPresensis;
use App\Filament\Resources\PermohonanPresensis\PermohonanPresensiResource;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Permohonan Izin di panel admin (/admin/permohonan-izin): operator dan super
 * admin. Hari ini Senin 7 Desember 2026 pukul 07.10; Sari wali kelas X-A dan
 * Darto wali kelas X-B.
 */
class PermohonanPresensiResourceTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        Storage::fake('local');
        Filament::setCurrentPanel('admin');

        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
        WaliKelas::factory()->create(['rombel_id' => $this->xb->id, 'ptk_id' => $this->darto->id]);
        $this->actingAs($this->operator);
    }

    public function test_operator_dan_super_admin_membuka_daftar(): void
    {
        foreach ([$this->operator, User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get('/admin/permohonan-izin')->assertOk()->assertSeeText('Permohonan Izin');
            $this->assertTrue(PermohonanPresensiResource::canViewAny());
        }
    }

    public function test_petugas_presensi_dan_guru_tidak_melihat_menu_dan_ditolak_di_server(): void
    {
        $piket = $this->guruContoh('Piket');
        $piket->user->assignRole(Peran::PetugasPresensi->value);
        $permohonan = $this->catat($this->andi);

        foreach (['petugas presensi' => $piket->user, 'wali kelas' => $this->sari->user] as $nama => $akun) {
            $this->actingAs($akun);

            $this->assertSame(403, $this->get('/admin/permohonan-izin')->status(), $nama);
            $this->assertFalse(PermohonanPresensiResource::canViewAny(), $nama);
            Livewire::test(ListPermohonanPresensis::class)->assertForbidden();
            $this->assertFalse($akun->can('update', $permohonan), $nama);
        }
    }

    public function test_daftar_kosong_tetap_memuat_wadah_dialog(): void
    {
        $this->halaman()
            ->assertSeeHtml('wire:partial="action-modals"')
            ->assertSee('Belum ada permohonan');
    }

    public function test_belum_diperiksa_paling_atas_terlama_lebih_dulu_dan_jumlahnya_di_menu(): void
    {
        $this->assertNull(PermohonanPresensiResource::getNavigationBadge());

        $dikonfirmasi = $this->catatPada('06:00', $this->andi);
        $terlama = $this->catatPada('06:10', $this->budi);
        $terbaru = $this->catatPada('06:20', $this->citra);
        $dibatalkan = $this->catatPada('06:30', $this->eka, $this->darto->user);
        app(PermohonanPresensiService::class)->konfirmasi($this->operator, $dikonfirmasi);
        app(PermohonanPresensiService::class)->batalkan($this->darto->user, $dibatalkan);

        $this->halaman()->assertCanSeeTableRecords([$terlama, $terbaru, $dibatalkan, $dikonfirmasi], inOrder: true);
        $this->assertSame('2', PermohonanPresensiResource::getNavigationBadge());
    }

    public function test_filter_status_dan_rombel(): void
    {
        $belum = $this->catat($this->andi);
        $ditolak = $this->catat($this->budi);
        $dikonfirmasi = $this->catat($this->eka, $this->darto->user);
        app(PermohonanPresensiService::class)->tolak($this->operator, $ditolak, 'Tidak ada surat');
        app(PermohonanPresensiService::class)->konfirmasi($this->operator, $dikonfirmasi);

        $this->halaman()
            ->filterTable('status', 'belum_diperiksa')
            ->assertCanSeeTableRecords([$belum])
            ->assertCanNotSeeTableRecords([$ditolak, $dikonfirmasi])
            ->filterTable('status', 'ditolak')
            ->assertCanSeeTableRecords([$ditolak])
            ->assertCanNotSeeTableRecords([$belum, $dikonfirmasi])
            ->filterTable('status', 'dikonfirmasi')
            ->assertCanSeeTableRecords([$dikonfirmasi])
            ->assertCanNotSeeTableRecords([$belum, $ditolak])
            ->removeTableFilters()
            ->filterTable('rombel_id', $this->xb->id)
            ->assertCanSeeTableRecords([$dikonfirmasi])
            ->assertCanNotSeeTableRecords([$belum, $ditolak]);
    }

    public function test_filter_dibatalkan_dan_ada_tanggal_gagal(): void
    {
        $biasa = $this->catat($this->andi);
        $dibatalkan = $this->catat($this->budi);
        app(PermohonanPresensiService::class)->batalkan($this->operator, $dibatalkan);
        $gagal = $this->catat($this->citra);
        $gagal->hari()->update(['status' => StatusPermohonanHari::Gagal->value, 'alasan_lewat' => PermohonanPresensiService::PESAN_GAGAL]);
        $ditolak = $this->catat($this->eka, $this->darto->user);
        app(PermohonanPresensiService::class)->tolak($this->operator, $ditolak, 'Tidak ada surat');

        $this->halaman()
            ->filterTable('status', 'dibatalkan')
            ->assertCanSeeTableRecords([$dibatalkan])
            ->assertCanNotSeeTableRecords([$biasa, $gagal, $ditolak])
            ->filterTable('status', 'belum_diperiksa')
            ->assertCanSeeTableRecords([$biasa, $gagal])
            ->assertCanNotSeeTableRecords([$dibatalkan, $ditolak])
            ->filterTable('status', 'gagal')
            ->assertCanSeeTableRecords([$gagal])
            ->assertCanNotSeeTableRecords([$biasa, $dibatalkan, $ditolak])
            ->assertSee(PermohonanPresensiService::PESAN_GAGAL);
    }

    public function test_konfirmasi_hanya_menandai(): void
    {
        $permohonan = $this->catat($this->andi);

        $this->halaman()
            ->callAction(TestAction::make('konfirmasi')->table($permohonan))
            ->assertNotified('Permohonan dikonfirmasi');

        $this->assertSame([PemeriksaanPermohonan::Dikonfirmasi, $this->operator->id], [$permohonan->refresh()->pemeriksaan, $permohonan->diperiksa_oleh]);
        $this->assertSame(StatusPermohonanHari::Diterapkan, $permohonan->hari()->sole()->status);
    }

    public function test_tolak_wajib_alasan_menampilkan_hasil_tiap_tanggal_lalu_membatalkan(): void
    {
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_selesai' => '2026-12-08']);

        $this->halaman()
            ->callAction(TestAction::make('tolak')->table($permohonan), ['alasan' => ''])
            ->assertHasFormErrors(['alasan' => 'required']);

        $this->halaman()
            ->mountAction(TestAction::make('tolak')->table($permohonan))
            ->assertMountedActionModalSee(['Tolak izin Andi?', 'Senin, 7 Des 2026: Catatan izin dihapus; belum ada presensi.', 'Selasa, 8 Des 2026: Dibatalkan sebelum berlaku.'])
            ->fillForm(['alasan' => 'Tidak ada surat'])
            ->callMountedAction()
            ->assertNotified(Notification::make()->success()->persistent()->title('Permohonan ditolak')->body('Senin, 7 Des 2026: Catatan izin dihapus; belum ada presensi.<br>Selasa, 8 Des 2026: Dibatalkan sebelum berlaku.'));

        $this->assertSame([PemeriksaanPermohonan::Ditolak, 'Tidak ada surat'], [$permohonan->refresh()->pemeriksaan, $permohonan->alasan_penolakan]);
        $this->assertNotNull($permohonan->dibatalkan_pada);
    }

    public function test_batalkan_menampilkan_hasil_tiap_tanggal_lalu_membatalkan(): void
    {
        $permohonan = $this->catat($this->andi);

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($permohonan))
            ->assertMountedActionModalSee(['Batalkan izin Andi?', 'Senin, 7 Des 2026: Catatan izin dihapus; belum ada presensi.'])
            ->callMountedAction()
            ->assertNotified('Izin dibatalkan');

        $this->assertSame([$this->operator->id, PemeriksaanPermohonan::BelumDiperiksa], [$permohonan->refresh()->dibatalkan_oleh, $permohonan->pemeriksaan]);
    }

    public function test_dialog_batal_operator_menyebut_yang_tetap_tanpa_batas_tujuh_hari_dan_tanpa_masuk_lebih_cepat(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 07:10:00', 'Asia/Jakarta'));
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_mulai' => '2026-12-31', 'tanggal_selesai' => '2027-01-01']);
        $this->travelTo(CarbonImmutable::parse('2027-01-11 09:00:00', 'Asia/Jakarta'));
        $ringkasan = 'Dibatalkan: 1 Januari. Tetap tercatat Izin: 31 Desember, karena semesternya sudah berakhir.';

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($permohonan))
            ->assertMountedActionModalSee([$ringkasan, 'Kamis, 31 Des 2026: Semester sudah berakhir, tetap berlaku.'])
            ->assertMountedActionModalDontSee('lewat batas')
            ->assertMountedActionModalDontSee('Hubungi operator')
            ->assertMountedActionModalDontSee('Bila siswa sudah masuk lebih cepat')
            ->callMountedAction()
            ->assertNotified(Notification::make()->success()->persistent()->title('Izin dibatalkan')->body(implode('<br>', [
                $ringkasan,
                '',
                'Kamis, 31 Des 2026: Semester sudah berakhir, tetap berlaku.',
                'Jumat, 1 Jan 2027: Dibatalkan sebelum berlaku.',
            ])));
    }

    public function test_tombol_mengikuti_keadaan_permohonan(): void
    {
        $belum = $this->catat($this->andi);
        $dikonfirmasi = $this->catat($this->budi);
        $batal = $this->catat($this->citra);
        app(PermohonanPresensiService::class)->konfirmasi($this->operator, $dikonfirmasi);
        app(PermohonanPresensiService::class)->batalkan($this->operator, $batal);

        $halaman = $this->halaman();

        foreach (['konfirmasi', 'tolak'] as $aksi) {
            $halaman->assertActionVisible(TestAction::make($aksi)->table($belum))
                ->assertActionHidden(TestAction::make($aksi)->table($dikonfirmasi))
                ->assertActionHidden(TestAction::make($aksi)->table($batal));
        }

        $halaman->assertActionVisible(TestAction::make('batalkan')->table($dikonfirmasi))
            ->assertActionHidden(TestAction::make('batalkan')->table($batal));
    }

    public function test_bukti_dibuka_lewat_rute_berizin(): void
    {
        Storage::disk('local')->put('bukti-permohonan/2026/contoh.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $tanpa = $this->catat($this->andi);
        $dengan = $this->catat($this->budi, tambahan: ['bukti' => 'bukti-permohonan/2026/contoh.png']);

        $this->halaman()
            ->assertActionHidden(TestAction::make('bukti')->table($tanpa))
            ->assertActionHasUrl(TestAction::make('bukti')->table($dengan), route('permohonan.bukti', $dengan));
    }

    public function test_resource_dikecualikan_dari_shield(): void
    {
        $this->assertContains(PermohonanPresensiResource::class, config('filament-shield.resources.exclude'));
    }

    private function halaman(): Testable
    {
        return Livewire::test(ListPermohonanPresensis::class);
    }

    /**
     * @param  array<string, mixed>  $tambahan
     */
    private function catat(Siswa $siswa, ?User $pencatat = null, array $tambahan = []): PermohonanPresensi
    {
        return app(PermohonanPresensiService::class)->catat($pencatat ?? $this->sari->user, [
            'siswa_id' => $siswa->id,
            'jenis' => 'izin',
            'tanggal_mulai' => '2026-12-07',
            'tanggal_selesai' => '2026-12-07',
            'alasan' => 'Acara keluarga',
            ...$tambahan,
        ]);
    }

    private function catatPada(string $jam, Siswa $siswa, ?User $pencatat = null): PermohonanPresensi
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-07 {$jam}:00", 'Asia/Jakarta'));

        return $this->catat($siswa, $pencatat);
    }
}
