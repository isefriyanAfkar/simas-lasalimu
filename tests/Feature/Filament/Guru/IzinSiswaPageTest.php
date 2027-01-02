<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Enums\JenisPermohonan;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Attendance\Services\RencanaHariBatal;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Siswa;
use App\Filament\Guru\Pages\IzinSiswa;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\Feature\Domains\Attendance\TapKios;
use Tests\TestCase;

/**
 * Halaman Izin Siswa di panel guru (/guru/izin-siswa): hanya wali kelas aktif.
 * Hari ini Senin 7 Desember 2026 pukul 07.10; Sari wali kelas X-A, presensi
 * berlaku mulai 1 Desember.
 */
class IzinSiswaPageTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;
    use TapKios;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private User $wali;

    private WaliKelas $waliKelas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        Storage::fake('local');
        Filament::setCurrentPanel('guru');

        $this->waliKelas = WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
        $this->wali = $this->sari->user;
        $this->actingAs($this->wali);
    }

    public function test_hanya_wali_kelas_aktif_membuka_halaman_dan_melihat_menu(): void
    {
        $this->get('/guru/izin-siswa')->assertOk()->assertSeeText('Izin Siswa');
        $this->assertTrue(IzinSiswa::shouldRegisterNavigation());

        $kepala = $this->guruContoh('Kepala');
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $kepala->id;
        $pengaturan->save();

        foreach ([$this->darto->user, $kepala->user, $this->operator, User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get('/guru/izin-siswa')->assertForbidden();
            $this->assertFalse(IzinSiswa::shouldRegisterNavigation());
        }

        $this->waliKelas->update(['tanggal_selesai' => '2026-12-01']);
        $this->actingAs($this->wali)->get('/guru/izin-siswa')->assertForbidden();
        $this->assertFalse(IzinSiswa::shouldRegisterNavigation());
    }

    public function test_daftar_kosong_tetap_memuat_wadah_dialog(): void
    {
        $this->halaman()
            ->assertSeeHtml('wire:partial="action-modals"')
            ->assertSee('Belum ada permohonan');
    }

    public function test_daftar_hanya_memuat_permohonan_siswa_rombelnya(): void
    {
        WaliKelas::factory()->create(['rombel_id' => $this->xb->id, 'ptk_id' => $this->darto->id]);
        $milikSendiri = $this->catat($this->andi);
        $lain = $this->catat($this->eka, $this->darto->user);

        $this->halaman()
            ->assertCanSeeTableRecords([$milikSendiri])
            ->assertCanNotSeeTableRecords([$lain]);
    }

    public function test_daftar_menampilkan_status_tiap_tanggal_pemeriksaan_alasan_penolakan_dan_gagal(): void
    {
        $ditolak = $this->catat($this->andi);
        app(PermohonanPresensiService::class)->tolak($this->operator, $ditolak, 'Suratnya tidak jelas');
        $gagal = PermohonanPresensi::factory()->create([
            'siswa_id' => $this->budi->id,
            'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
            'rombel_id' => $this->xa->id,
            'tanggal_mulai' => '2026-12-07',
            'tanggal_selesai' => '2026-12-07',
        ]);
        $gagal->hari()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-07', 'status' => StatusPermohonanHari::Gagal, 'alasan_lewat' => PermohonanPresensiService::PESAN_GAGAL]);

        $this->halaman()
            ->assertSee('Senin, 7 Des 2026 — Dibatalkan')
            ->assertSee('Ditolak')
            ->assertSee('Alasan ditolak: Suratnya tidak jelas')
            ->assertSee('Senin, 7 Des 2026 — '.PermohonanPresensiService::PESAN_GAGAL);
    }

    public function test_pilihan_siswa_hanya_siswa_aktif_di_rombelnya(): void
    {
        $this->halaman()
            ->mountAction('catat')
            ->assertFormFieldExists('siswa_id', fn (Select $field): bool => array_keys($field->getOptions()) === [$this->andi->id, $this->budi->id, $this->citra->id]);
    }

    public function test_mencatat_menerapkan_dan_menyebutkan_tanggal_yang_dilewati_beserta_sebabnya(): void
    {
        $this->tapKios($this->andi, '2026-12-07 07:00:00');

        $this->halaman()
            ->callAction('catat', $this->isian($this->andi, ['tanggal_selesai' => '2026-12-08']))
            ->assertHasNoFormErrors()
            ->assertNotified(Notification::make()->warning()->persistent()->title('Izin dicatat')->body('Dilewati:<br>Senin, 7 Des 2026 — Sudah tercatat Hadir.<br>1 tanggal mendatang diterapkan pada harinya.'));

        $permohonan = PermohonanPresensi::query()->sole();
        $this->assertSame([JenisPermohonan::Izin, 'Acara keluarga', $this->wali->id], [$permohonan->jenis, $permohonan->alasan, $permohonan->diajukan_oleh]);
    }

    public function test_libur_dan_semua_diterapkan_disebutkan_apa_adanya(): void
    {
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-12-04']);

        $this->halaman()
            ->callAction('catat', $this->isian($this->andi, ['jenis' => 'sakit', 'tanggal_mulai' => '2026-12-04']))
            ->assertNotified(Notification::make()->warning()->persistent()->title('Sakit dicatat')->body('Dilewati:<br>Jumat, 4 Des 2026 — Bukan hari sekolah.<br>Sabtu, 5 Des 2026 — Bukan hari sekolah.<br>Minggu, 6 Des 2026 — Bukan hari sekolah.'));

        $this->halaman()
            ->callAction('catat', $this->isian($this->budi))
            ->assertNotified(Notification::make()->success()->title('Izin dicatat')->body('Semua tanggal diterapkan.'));

        $this->assertSame(StatusPresensi::Izin, PresensiHarian::query()->where('siswa_id', $this->budi->id)->sole()->status);
    }

    public function test_bukti_diunggah_ke_disk_privat_dengan_nama_acak(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian($this->andi, ['bukti' => $this->gambar('surat dokter andi.png')]))
            ->assertHasNoFormErrors();

        $path = (string) PermohonanPresensi::query()->sole()->bukti_path;
        $this->assertMatchesRegularExpression('#^bukti-permohonan/2026/[0-9a-f\-]{36}\.png$#', $path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_penolakan_service_tampil_di_field_dan_tidak_menyimpan_apa_pun(): void
    {
        $this->catat($this->andi);

        $this->halaman()
            ->callAction('catat', $this->isian($this->andi))
            ->assertHasFormErrors(['tanggal_mulai']);

        $this->assertSame(1, PermohonanPresensi::query()->count());
    }

    public function test_sesudah_ditolak_isian_bisa_diperbaiki_dan_dikirim_lagi_dengan_bukti_yang_sama(): void
    {
        $this->catat($this->andi);

        $this->halaman()
            ->callAction('catat', $this->isian($this->andi, ['bukti' => $this->gambar()]))
            ->assertHasFormErrors(['tanggal_mulai'])
            ->fillForm(['tanggal_mulai' => '2026-12-08', 'tanggal_selesai' => '2026-12-08'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $baru = PermohonanPresensi::query()->latest('id')->firstOrFail();
        $this->assertSame(2, PermohonanPresensi::query()->count());
        $this->assertNotNull($baru->bukti_path);
        Storage::disk('local')->assertExists((string) $baru->bukti_path);
    }

    public function test_siswa_di_luar_rombelnya_ditolak(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian($this->eka))
            ->assertHasFormErrors(['siswa_id']);

        $this->assertSame(0, PermohonanPresensi::query()->count());
    }

    public function test_tautan_bukti_hanya_bila_ada_bukti(): void
    {
        $tanpa = $this->catat($this->andi);
        $dengan = $this->catat($this->budi, tambahan: ['bukti' => $this->simpanBukti()]);

        $this->halaman()
            ->assertActionHidden(TestAction::make('bukti')->table($tanpa))
            ->assertActionVisible(TestAction::make('bukti')->table($dengan))
            ->assertActionHasUrl(TestAction::make('bukti')->table($dengan), route('permohonan.bukti', $dengan));
    }

    public function test_dialog_batal_menyebut_nama_tanggal_dan_status_hasil_lalu_membatalkan(): void
    {
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_selesai' => '2026-12-08']);

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($permohonan))
            ->assertMountedActionModalSee(['Batalkan izin Andi?', 'Senin, 7 Des 2026: Catatan izin dihapus; belum ada presensi.', 'Selasa, 8 Des 2026: Dibatalkan sebelum berlaku.'])
            ->callMountedAction()
            ->assertNotified(Notification::make()->success()->persistent()->title('Izin dibatalkan')->body('Senin, 7 Des 2026: Catatan izin dihapus; belum ada presensi.<br>Selasa, 8 Des 2026: Dibatalkan sebelum berlaku.'));

        $this->assertNotNull($permohonan->refresh()->dibatalkan_pada);
    }

    public function test_masuk_lebih_cepat_menampilkan_hasil_tanggal_terpilih_lalu_memendekkan(): void
    {
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_selesai' => '2026-12-09']);

        $this->halaman()
            ->mountAction(TestAction::make('masukLebihCepat')->table($permohonan))
            ->assertMountedActionModalSee('Andi masuk lebih cepat')
            ->fillForm(['tanggal_masuk' => '2026-12-08'])
            ->assertMountedActionModalSee(['Selasa, 8 Des 2026: Dibatalkan sebelum berlaku.', 'Rabu, 9 Des 2026: Dibatalkan sebelum berlaku.'])
            ->assertMountedActionModalDontSee('Senin, 7 Des 2026: ')
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Izin dipendekkan');

        $this->assertSame(
            [StatusPermohonanHari::Diterapkan, StatusPermohonanHari::Dibatalkan, StatusPermohonanHari::Dibatalkan],
            $permohonan->hari()->get()->pluck('status')->all(),
        );
    }

    public function test_masuk_lebih_cepat_berlaku_walau_awal_permohonan_sudah_lewat_tujuh_hari(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-11 07:10:00', 'Asia/Jakarta'));
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_mulai' => '2027-01-10', 'tanggal_selesai' => '2027-01-25']);
        $this->travelTo(CarbonImmutable::parse('2027-01-20 07:10:00', 'Asia/Jakarta'));

        $this->halaman()
            ->mountAction(TestAction::make('masukLebihCepat')->table($permohonan))
            ->fillForm(['tanggal_masuk' => '2027-01-20'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Izin dipendekkan');

        $dibatalkan = $permohonan->hari()->get()
            ->filter(fn (PermohonanPresensiHari $hari): bool => $hari->status === StatusPermohonanHari::Dibatalkan)
            ->map(fn (PermohonanPresensiHari $hari): string => $hari->tanggal->toDateString())
            ->values()->all();
        $this->assertSame(['2027-01-20', '2027-01-21', '2027-01-22', '2027-01-23', '2027-01-24', '2027-01-25'], $dibatalkan);
    }

    public function test_pembatalan_yang_tertolak_batas_tujuh_hari_hanya_mengarahkan_ke_operator(): void
    {
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01']);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00', 'Asia/Jakarta'));

        $this->halaman()
            ->callAction(TestAction::make('batalkan')->table($permohonan))
            ->assertNotified(Notification::make()->danger()->persistent()->title('Tidak ada tanggal yang bisa dibatalkan: sudah lewat batas 7 hari. Hubungi operator.'));

        $this->assertNull($permohonan->refresh()->dibatalkan_pada);
    }

    public function test_dialog_batal_sebagian_menyebut_yang_dibatalkan_yang_tetap_dan_sebabnya(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-13 07:10:00', 'Asia/Jakarta'));
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_mulai' => '2027-01-11', 'tanggal_selesai' => '2027-01-15']);
        $this->travelTo(CarbonImmutable::parse('2027-01-20 07:10:00', 'Asia/Jakarta'));
        $ringkasan = 'Dibatalkan: 13–15 Januari. Tetap tercatat Izin: 11–12 Januari, karena sudah lewat batas 7 hari. Hubungi operator bila perlu diubah.';

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($permohonan))
            ->assertMountedActionModalSee([
                $ringkasan,
                'Bila siswa sudah masuk lebih cepat, pakai Masuk lebih cepat, paling awal 13 Januari.',
                'Senin, 11 Jan 2027: Lebih dari 7 hari yang lalu, tetap berlaku.',
            ])
            ->callMountedAction()
            ->assertNotified(Notification::make()->success()->persistent()->title('Izin dibatalkan')->body(implode('<br>', [
                $ringkasan,
                '',
                'Senin, 11 Jan 2027: Lebih dari 7 hari yang lalu, tetap berlaku. Hubungi operator.',
                'Selasa, 12 Jan 2027: Lebih dari 7 hari yang lalu, tetap berlaku. Hubungi operator.',
                'Rabu, 13 Jan 2027: Catatan izin dihapus; belum ada presensi.',
                'Kamis, 14 Jan 2027: Dibatalkan sebelum berlaku.',
                'Jumat, 15 Jan 2027: Dibatalkan sebelum berlaku.',
            ])));

        $this->assertSame(
            [StatusPermohonanHari::Diterapkan, StatusPermohonanHari::Diterapkan, StatusPermohonanHari::Dibatalkan, StatusPermohonanHari::Dibatalkan, StatusPermohonanHari::Dibatalkan],
            $permohonan->hari()->get()->pluck('status')->all(),
        );
    }

    public function test_dialog_batal_yang_semua_tanggalnya_tertahan_tanpa_saran_masuk_lebih_cepat(): void
    {
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01']);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00', 'Asia/Jakarta'));

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($permohonan))
            ->assertMountedActionModalSee('Tetap tercatat Izin: 1 Desember, karena sudah lewat batas 7 hari. Hubungi operator bila perlu diubah.')
            ->assertMountedActionModalDontSee('Dibatalkan: ')
            ->assertMountedActionModalDontSee('Bila siswa sudah masuk lebih cepat');
    }

    public function test_dialog_batal_tanpa_tanggal_tertahan_tidak_menambah_kalimat_soal_batas(): void
    {
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_selesai' => '2026-12-08']);

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($permohonan))
            ->assertMountedActionModalSee('Senin, 7 Des 2026: Catatan izin dihapus; belum ada presensi.')
            ->assertMountedActionModalDontSee('Tetap tercatat')
            ->assertMountedActionModalDontSee('lewat batas')
            ->assertMountedActionModalDontSee('Bila siswa sudah masuk lebih cepat');
    }

    public function test_tanggal_semester_berakhir_disebut_sebabnya_tanpa_mengarahkan_ke_operator(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 07:10:00', 'Asia/Jakarta'));
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_mulai' => '2026-12-31', 'tanggal_selesai' => '2026-12-31']);
        // Sudah lewat 7 hari dan semesternya juga sudah berakhir.
        $this->travelTo(CarbonImmutable::parse('2027-01-11 07:10:00', 'Asia/Jakarta'));

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($permohonan))
            ->assertMountedActionModalSee([
                'Tetap tercatat Izin: 31 Desember, karena semesternya sudah berakhir.',
                'Kamis, 31 Des 2026: Semester sudah berakhir, tetap berlaku.',
            ])
            ->assertMountedActionModalDontSee('Hubungi operator')
            ->assertMountedActionModalDontSee('lewat batas')
            ->callMountedAction()
            ->assertNotified(Notification::make()->danger()->persistent()->title('Tidak ada tanggal yang bisa dibatalkan: semesternya sudah berakhir.'));

        $this->assertNull($permohonan->refresh()->dibatalkan_pada);
    }

    public function test_batal_sebagian_dengan_dua_sebab_mengarahkan_ke_operator_hanya_untuk_yang_lewat_batas(): void
    {
        $permohonan = $this->catatMelintasiSemester('2027-01-05');
        $ringkasan = 'Dibatalkan: 4–5 Januari. Tetap tercatat Izin: 31 Desember, karena semesternya sudah berakhir; 1 Januari, karena sudah lewat batas 7 hari. Hubungi operator bila 1 Januari perlu diubah.';

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($permohonan))
            ->assertMountedActionModalSee($ringkasan)
            ->callMountedAction()
            ->assertNotified(Notification::make()->success()->persistent()->title('Izin dibatalkan')->body(implode('<br>', [
                $ringkasan,
                '',
                'Kamis, 31 Des 2026: Semester sudah berakhir, tetap berlaku.',
                'Jumat, 1 Jan 2027: Lebih dari 7 hari yang lalu, tetap berlaku. Hubungi operator.',
                'Senin, 4 Jan 2027: Catatan izin dihapus; belum ada presensi.',
                'Selasa, 5 Jan 2027: Dibatalkan sebelum berlaku.',
            ])));
    }

    public function test_penolakan_batal_dengan_dua_sebab_menyebut_sebab_per_kelompok_tanggal(): void
    {
        $permohonan = $this->catatMelintasiSemester('2027-01-01');

        $this->halaman()
            ->mountAction(TestAction::make('batalkan')->table($permohonan))
            ->assertMountedActionModalSee('Tetap tercatat Izin: 31 Desember, karena semesternya sudah berakhir; 1 Januari, karena sudah lewat batas 7 hari. Hubungi operator bila 1 Januari perlu diubah.')
            ->callMountedAction()
            ->assertNotified(Notification::make()->danger()->persistent()->title('Tidak ada tanggal yang bisa dibatalkan: 31 Desember karena semesternya sudah berakhir; 1 Januari karena sudah lewat batas 7 hari. Hubungi operator bila 1 Januari perlu diubah.'));

        $this->assertNull($permohonan->refresh()->dibatalkan_pada);
    }

    public function test_rentang_ringkas_menyebut_bulan_dan_tahun_seperlunya(): void
    {
        $this->assertSame(
            ['13 Januari', '13–25 Januari', '28 Januari–3 Februari', '28 Desember 2026–3 Januari 2027'],
            [
                RencanaHariBatal::rentangSingkat('2027-01-13', '2027-01-13'),
                RencanaHariBatal::rentangSingkat('2027-01-13', '2027-01-25'),
                RencanaHariBatal::rentangSingkat('2027-01-28', '2027-02-03'),
                RencanaHariBatal::rentangSingkat('2026-12-28', '2027-01-03'),
            ],
        );
    }

    public function test_permohonan_yang_sudah_dibatalkan_tidak_punya_tombol_batal(): void
    {
        $permohonan = $this->catat($this->andi);
        app(PermohonanPresensiService::class)->batalkan($this->wali, $permohonan);

        $this->halaman()
            ->assertActionHidden(TestAction::make('batalkan')->table($permohonan))
            ->assertActionHidden(TestAction::make('masukLebihCepat')->table($permohonan));
    }

    private function halaman(): Testable
    {
        return Livewire::test(IzinSiswa::class);
    }

    /**
     * Izin Andi dari 31 Desember (hari terakhir semester Ganjil), diterapkan
     * sampai 4 Januari, lalu dilihat pada 11 Januari: 31 Desember tertahan
     * karena semesternya berakhir, 1 Januari karena lewat 7 hari, dan mulai 4
     * Januari masih bisa dibatalkan wali kelas.
     */
    private function catatMelintasiSemester(string $selesai): PermohonanPresensi
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 07:10:00', 'Asia/Jakarta'));
        $permohonan = $this->catat($this->andi, tambahan: ['tanggal_mulai' => '2026-12-31', 'tanggal_selesai' => $selesai]);

        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:10:00', 'Asia/Jakarta'));
        app(PermohonanPresensiService::class)->terapkanYangJatuhTempo();
        $this->travelTo(CarbonImmutable::parse('2027-01-11 07:10:00', 'Asia/Jakarta'));

        return $permohonan;
    }

    /**
     * @param  array<string, mixed>  $tambahan
     */
    private function catat(Siswa $siswa, ?User $pencatat = null, array $tambahan = []): PermohonanPresensi
    {
        return app(PermohonanPresensiService::class)->catat($pencatat ?? $this->wali, $this->isian($siswa, $tambahan));
    }

    /**
     * @param  array<string, mixed>  $tambahan
     * @return array<string, mixed>
     */
    private function isian(Siswa $siswa, array $tambahan = []): array
    {
        return [
            'siswa_id' => $siswa->id,
            'jenis' => 'izin',
            'tanggal_mulai' => '2026-12-07',
            'tanggal_selesai' => '2026-12-07',
            'alasan' => 'Acara keluarga',
            ...$tambahan,
        ];
    }

    private function gambar(string $nama = 'bukti.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nama, (string) base64_decode(self::PNG));
    }

    private function simpanBukti(): string
    {
        Storage::disk('local')->put('bukti-permohonan/2026/contoh.png', (string) base64_decode(self::PNG));

        return 'bukti-permohonan/2026/contoh.png';
    }
}
