<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\SuratMasuk;
use App\Domains\Persuratan\Services\SuratMasukService;
use App\Filament\Guru\Pages\Persuratan\RegisterSuratMasuk;
use App\Filament\Pages\LihatRegisterSuratMasuk;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\MenyiapkanSuratKeluar;
use Tests\TestCase;

/**
 * Layar surat masuk: Surat Masuk di panel guru (/guru/surat-masuk) dan
 * Register Surat Masuk di panel admin (/admin/register-surat-masuk). Yang
 * diuji adalah perilakunya: baris yang terbentuk atau berubah sesudah aksi
 * di layar, siapa melihat apa, dan berkas pindaian di disk privat. Waktu
 * dibekukan pada 15 Januari 2026.
 */
class SuratMasukPageTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MenyiapkanSuratKeluar;

    private const string PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanSuratKeluar();
        Storage::fake('local');
        Filament::setCurrentPanel('guru');
    }

    private function halaman(?User $akun = null): Testable
    {
        Filament::setCurrentPanel('guru');
        $this->actingAs($akun ?? $this->petugas);

        return Livewire::test(RegisterSuratMasuk::class);
    }

    private function halamanAdmin(User $akun): Testable
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($akun);

        return Livewire::test(LihatRegisterSuratMasuk::class);
    }

    /**
     * @param  array<string, mixed>  $ubah
     * @return array<string, mixed>
     */
    private function isian(array $ubah = []): array
    {
        return array_merge([
            'tanggal_terima' => '2026-01-15',
            'nomor_surat' => '800/001/DIKBUD/2026',
            'tanggal_surat' => '2026-01-10',
            'instansi_pengirim' => 'Dinas Pendidikan Provinsi',
            'hal' => 'Undangan rapat koordinasi',
            'sifat' => 'biasa',
        ], $ubah);
    }

    private function surat(array $ubah = []): SuratMasuk
    {
        return app(SuratMasukService::class)->catat($this->petugas, $this->isian($ubah));
    }

    private function pdf(string $nama = 'scan.pdf', int $ukuranKb = 0): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nama, self::PDF.str_repeat('a', $ukuranKb * 1024));
    }

    public function test_petugas_tendik_dan_kepala_sekolah_membuka_halaman_dan_melihat_menunya(): void
    {
        foreach ([$this->petugas, $this->kepala->user] as $akun) {
            $this->actingAs($akun)->get('/guru/surat-masuk')->assertOk()->assertSeeText('Surat Masuk');
            $this->assertTrue(RegisterSuratMasuk::shouldRegisterNavigation());
        }
    }

    public function test_guru_biasa_dan_tendik_bukan_petugas_ditolak_dan_tak_melihat_menu(): void
    {
        foreach ([Ptk::factory()->create()->user, Ptk::factory()->tendik()->create()->user] as $akun) {
            $this->actingAs($akun)->get('/guru/surat-masuk')->assertForbidden();
            $this->assertFalse(RegisterSuratMasuk::shouldRegisterNavigation());
            Livewire::test(RegisterSuratMasuk::class)->assertForbidden();
        }
    }

    public function test_operator_dan_super_admin_membuka_register_admin_tetapi_petugas_dan_kepala_sekolah_tidak(): void
    {
        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get('/admin/register-surat-masuk')->assertOk()->assertSeeText('Register Surat Masuk');
        }

        foreach ([$this->petugas, $this->kepala->user, Ptk::factory()->create()->user] as $akun) {
            $this->actingAs($akun)->get('/admin/register-surat-masuk')->assertForbidden();
        }
    }

    public function test_catat_lewat_layar_membuat_baris_dengan_nomor_agenda_dan_pencatat(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian(['pengantar_nama' => 'Pak Ali', 'pengantar_hp' => '+6281234567', 'sifat' => 'rahasia']))
            ->assertHasNoFormErrors();

        $baris = SuratMasuk::query()->sole();
        $this->assertSame([2026, 1], [$baris->tahun, $baris->urut]);
        $this->assertSame('Undangan rapat koordinasi', $baris->hal);
        $this->assertSame('rahasia', $baris->sifat->value);
        $this->assertSame('Pak Ali', $baris->pengantar_nama);
        $this->assertSame('+6281234567', $baris->pengantar_hp);
        $this->assertNull($baris->pindaian);
        $this->assertSame($this->petugas->id, $baris->dicatat_oleh);
    }

    public function test_formulir_catat_terisi_tanggal_hari_ini_dan_sifat_biasa(): void
    {
        $this->halaman()
            ->mountAction('catat')
            ->assertSchemaStateSet(['tanggal_terima' => '2026-01-15', 'sifat' => 'biasa']);
    }

    public function test_catat_dengan_isian_tak_sah_tampil_di_kolomnya_dan_tidak_menyimpan(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian(['hal' => '', 'instansi_pengirim' => '']))
            ->assertHasFormErrors(['hal', 'instansi_pengirim']);

        $this->assertSame(0, SuratMasuk::query()->count());
    }

    public function test_catat_dengan_pindaian_menyimpan_berkas_acak_di_disk_privat_folder_tahun(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian(['pindaian' => $this->pdf('scan asli.pdf')]))
            ->assertHasNoFormErrors();

        $path = (string) SuratMasuk::query()->sole()->pindaian;
        $this->assertMatchesRegularExpression('#^pindaian-surat-masuk/2026/[0-9a-f-]{36}\.pdf$#', $path);
        Storage::disk('local')->assertExists($path);
        $this->assertCount(1, Storage::disk('local')->allFiles('pindaian-surat-masuk'));
    }

    public function test_folder_pindaian_mengikuti_tahun_tanggal_terima(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian(['tanggal_terima' => '2027-02-03', 'pindaian' => $this->pdf()]))
            ->assertHasNoFormErrors();

        $this->assertStringStartsWith('pindaian-surat-masuk/2027/', (string) SuratMasuk::query()->sole()->pindaian);
    }

    public function test_pindaian_sekitar_empat_megabyte_diterima(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian(['pindaian' => $this->pdf('besar.pdf', 4000)]))
            ->assertHasNoFormErrors();

        $this->assertNotNull(SuratMasuk::query()->sole()->pindaian);
    }

    public function test_pindaian_lebih_dari_lima_megabyte_ditolak_di_layar_dan_tidak_tersimpan(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian(['pindaian' => $this->pdf('terlalu-besar.pdf', 5200)]))
            ->assertHasFormErrors(['pindaian']);

        $this->assertSame(0, SuratMasuk::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('pindaian-surat-masuk'));
    }

    public function test_pindaian_bertipe_lain_ditolak_di_layar(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian(['pindaian' => UploadedFile::fake()->createWithContent('macro.docx', 'PK bukan pindaian')]))
            ->assertHasFormErrors(['pindaian']);

        $this->assertSame(0, SuratMasuk::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('pindaian-surat-masuk'));
    }

    public function test_isian_ditolak_service_membuang_berkas_yang_sudah_terunggah(): void
    {
        $this->halaman()
            ->callAction('catat', $this->isian(['pengantar_hp' => '12345', 'pindaian' => $this->pdf()]))
            ->assertHasFormErrors(['pengantar_hp']);

        $this->assertSame(0, SuratMasuk::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('pindaian-surat-masuk'));
    }

    public function test_koreksi_lewat_layar_mengubah_isian_tanpa_mengubah_nomor_agenda(): void
    {
        $this->surat();
        $surat = $this->surat(['nomor_surat' => '800/002/DIKBUD/2026']);

        $this->halaman()
            ->callAction(TestAction::make('koreksi')->table($surat), $this->isian([
                'nomor_surat' => '800/099/DIKBUD/2026',
                'hal' => '  Undangan   rapat  ',
                'sifat' => 'segera',
                'pengantar_nama' => 'Bu Sari',
            ]))
            ->assertHasNoFormErrors();

        $surat->refresh();
        $this->assertSame([2026, 2], [$surat->tahun, $surat->urut]);
        $this->assertSame('800/099/DIKBUD/2026', $surat->nomor_surat);
        $this->assertSame('Undangan rapat', $surat->hal);
        $this->assertSame('segera', $surat->sifat->value);
        $this->assertSame('Bu Sari', $surat->pengantar_nama);

        $log = Activity::query()->where('event', 'surat_masuk_dikoreksi')->sole();
        $this->assertSame(['nomor_surat', 'hal', 'sifat', 'pengantar_nama'], $log->properties['kolom']);
        $this->assertStringNotContainsString('Bu Sari', json_encode($log->properties));
    }

    public function test_formulir_koreksi_terisi_dari_baris_tersimpan(): void
    {
        $surat = $this->surat(['pengantar_nama' => 'Pak Ali', 'sifat' => 'penting']);

        $this->halaman()
            ->mountAction(TestAction::make('koreksi')->table($surat))
            ->assertSchemaStateSet([
                'tanggal_terima' => '2026-01-15',
                'nomor_surat' => '800/001/DIKBUD/2026',
                'instansi_pengirim' => 'Dinas Pendidikan Provinsi',
                'sifat' => 'penting',
                'pengantar_nama' => 'Pak Ali',
            ]);
    }

    public function test_koreksi_yang_memindahkan_tahun_tampil_di_kolom_tanggal_terima(): void
    {
        $surat = $this->surat();

        $this->halaman()
            ->callAction(TestAction::make('koreksi')->table($surat), $this->isian(['tanggal_terima' => '2027-01-02']))
            ->assertHasFormErrors(['tanggal_terima']);

        $this->assertSame('2026-01-15', $surat->refresh()->tanggal_terima->toDateString());
    }

    public function test_batal_lewat_layar_menandai_surat_dan_nomor_agenda_tetap_terpakai(): void
    {
        $surat = $this->surat();

        $this->halaman()
            ->callAction(TestAction::make('batal')->table($surat), ['alasan_batal' => 'Salah catat instansi.'])
            ->assertHasNoFormErrors()
            ->assertNotified('Surat masuk dibatalkan');

        $surat->refresh();
        $this->assertTrue($surat->sudahBatal());
        $this->assertSame('Salah catat instansi.', $surat->alasan_batal);
        $this->assertSame($this->petugas->id, $surat->dibatalkan_oleh);

        $berikut = $this->surat(['nomor_surat' => '800/002/DIKBUD/2026']);
        $this->assertSame(2, $berikut->urut);
    }

    public function test_batal_tanpa_alasan_ditolak_di_kolomnya(): void
    {
        $surat = $this->surat();

        $this->halaman()
            ->callAction(TestAction::make('batal')->table($surat), ['alasan_batal' => ''])
            ->assertHasFormErrors(['alasan_batal']);

        $this->assertFalse($surat->refresh()->sudahBatal());
    }

    public function test_surat_batal_tampil_berlabel_batal_dan_aksi_ubahnya_tersembunyi(): void
    {
        $aktif = $this->surat();
        $batal = $this->surat(['nomor_surat' => '800/002/DIKBUD/2026']);
        app(SuratMasukService::class)->batal($this->petugas, $batal, 'Salah catat.');

        $halaman = $this->halaman()
            ->assertTableColumnStateSet('status_label', 'Aktif', $aktif)
            ->assertTableColumnStateSet('status_label', 'Batal', $batal);

        foreach (['koreksi', 'gantiPindaian', 'batal'] as $aksi) {
            $halaman->assertActionVisible(TestAction::make($aksi)->table($aktif))
                ->assertActionHidden(TestAction::make($aksi)->table($batal));
        }
    }

    public function test_ganti_pindaian_lewat_layar_memakai_berkas_baru_dan_menghapus_yang_lama(): void
    {
        $surat = $this->surat();
        $this->halaman()->callAction(TestAction::make('gantiPindaian')->table($surat), ['pindaian' => $this->pdf('satu.pdf')])->assertHasNoFormErrors();
        $lama = (string) $surat->refresh()->pindaian;

        $this->halaman()->callAction(TestAction::make('gantiPindaian')->table($surat), ['pindaian' => $this->pdf('dua.pdf')])->assertHasNoFormErrors();

        $baru = (string) $surat->refresh()->pindaian;
        $this->assertNotSame($lama, $baru);
        Storage::disk('local')->assertMissing($lama);
        Storage::disk('local')->assertExists($baru);
        $this->assertStringStartsWith('pindaian-surat-masuk/2026/', $baru);
    }

    public function test_lepas_pindaian_lewat_layar_menghapus_berkas_dan_aksinya_hanya_bila_ada_pindaian(): void
    {
        $tanpa = $this->surat();
        $dengan = $this->surat(['nomor_surat' => '800/002/DIKBUD/2026']);
        $this->halaman()->callAction(TestAction::make('gantiPindaian')->table($dengan), ['pindaian' => $this->pdf()]);
        $path = (string) $dengan->refresh()->pindaian;

        $halaman = $this->halaman()
            ->assertActionHidden(TestAction::make('lepasPindaian')->table($tanpa))
            ->assertActionVisible(TestAction::make('lepasPindaian')->table($dengan))
            ->callAction(TestAction::make('lepasPindaian')->table($dengan));

        $this->assertNull($dengan->refresh()->pindaian);
        Storage::disk('local')->assertMissing($path);
        $halaman->assertActionHidden(TestAction::make('lepasPindaian')->table($dengan));
    }

    public function test_pindaian_tampil_hanya_lewat_rute_berizin_bukan_url_publik(): void
    {
        $ada = $this->surat();
        $this->halaman()->callAction(TestAction::make('gantiPindaian')->table($ada), ['pindaian' => $this->pdf()]);
        $tanpa = $this->surat(['nomor_surat' => '800/002/DIKBUD/2026']);

        $this->halaman()
            ->assertActionVisible(TestAction::make('lihatPindaian')->table($ada))
            ->assertActionHidden(TestAction::make('lihatPindaian')->table($tanpa))
            ->assertActionHasUrl(TestAction::make('lihatPindaian')->table($ada), route('surat-masuk.pindaian', $ada))
            ->assertTableColumnStateSet('pindaian_ada', 'Ada', $ada)
            ->assertTableColumnStateSet('pindaian_ada', 'Belum ada', $tanpa);

        $this->assertStringNotContainsString('storage', route('surat-masuk.pindaian', $ada));
    }

    public function test_kepala_sekolah_hanya_membaca_tanpa_aksi_tulis(): void
    {
        $surat = $this->surat();

        $halaman = $this->halaman($this->kepala->user)->assertCanSeeTableRecords([$surat]);
        $halaman->assertActionHidden('catat');

        foreach (['koreksi', 'gantiPindaian', 'lepasPindaian', 'batal'] as $aksi) {
            $halaman->assertActionHidden(TestAction::make($aksi)->table($surat));
        }
    }

    public function test_petugas_yang_juga_operator_tetap_menulis_sebagai_petugas(): void
    {
        $this->petugas->assignRole('operator');

        $this->halaman()->assertActionVisible('catat');
    }

    public function test_register_admin_hanya_membaca_dengan_tautan_pindaian(): void
    {
        $surat = $this->surat();
        $this->halaman()->callAction(TestAction::make('gantiPindaian')->table($surat), ['pindaian' => $this->pdf()]);

        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            $halaman = $this->halamanAdmin($akun)->assertCanSeeTableRecords([$surat]);

            foreach (['koreksi', 'gantiPindaian', 'lepasPindaian', 'batal'] as $aksi) {
                $halaman->assertActionDoesNotExist(TestAction::make($aksi)->table($surat));
            }

            $halaman->assertActionDoesNotExist('catat')
                ->assertActionHasUrl(TestAction::make('lihatPindaian')->table($surat), route('surat-masuk.pindaian', $surat));
        }
    }

    public function test_kolom_register_memuat_nomor_agenda_tanggal_instansi_hal_sifat_pengantar_dan_status(): void
    {
        $surat = $this->surat(['pengantar_nama' => 'Pak Ali', 'sifat' => 'penting']);

        $this->halaman($this->kepala->user)
            ->assertTableColumnStateSet('urut', '001/2026', $surat)
            ->assertTableColumnFormattedStateSet('tanggal_terima', '15 Jan 2026', $surat)
            ->assertTableColumnStateSet('nomor_surat', '800/001/DIKBUD/2026', $surat)
            ->assertTableColumnFormattedStateSet('tanggal_surat', '10 Jan 2026', $surat)
            ->assertTableColumnStateSet('instansi_pengirim', 'Dinas Pendidikan Provinsi', $surat)
            ->assertTableColumnStateSet('hal', 'Undangan rapat koordinasi', $surat)
            ->assertTableColumnFormattedStateSet('sifat', 'Penting', $surat)
            ->assertTableColumnStateSet('pengantar_nama', 'Pak Ali', $surat)
            ->assertTableColumnStateSet('status_label', 'Aktif', $surat);
    }

    public function test_filter_tahun_sifat_status_dan_belum_ada_pindaian(): void
    {
        $lama = SuratMasuk::factory()->create(['tahun' => 2025, 'urut' => 4, 'sifat' => 'segera', 'dicatat_oleh' => $this->petugas->id]);
        $biasa = $this->surat();
        $penting = $this->surat(['nomor_surat' => '800/002/DIKBUD/2026', 'sifat' => 'penting']);
        $batal = $this->surat(['nomor_surat' => '800/003/DIKBUD/2026']);
        app(SuratMasukService::class)->batal($this->petugas, $batal, 'Salah catat.');
        $this->halaman()->callAction(TestAction::make('gantiPindaian')->table($biasa), ['pindaian' => $this->pdf()]);

        $this->halaman()
            ->filterTable('tahun', 2025)
            ->assertCanSeeTableRecords([$lama])
            ->assertCanNotSeeTableRecords([$biasa, $penting, $batal]);

        $this->halaman()
            ->filterTable('sifat', 'penting')
            ->assertCanSeeTableRecords([$penting])
            ->assertCanNotSeeTableRecords([$biasa, $batal, $lama]);

        $this->halaman()
            ->filterTable('status', 'batal')
            ->assertCanSeeTableRecords([$batal])
            ->assertCanNotSeeTableRecords([$biasa, $penting, $lama]);

        $this->halaman()
            ->filterTable('status', 'aktif')
            ->assertCanSeeTableRecords([$biasa, $penting, $lama])
            ->assertCanNotSeeTableRecords([$batal]);

        $this->halaman()
            ->filterTable('belum_ada_pindaian', true)
            ->assertCanSeeTableRecords([$penting, $batal, $lama])
            ->assertCanNotSeeTableRecords([$biasa]);
    }

    public function test_cari_menurut_hal_dan_instansi_pengirim(): void
    {
        $a = $this->surat(['hal' => 'Undangan lomba', 'instansi_pengirim' => 'Dinas Pendidikan']);
        $b = $this->surat(['nomor_surat' => '800/002/DIKBUD/2026', 'hal' => 'Permohonan data', 'instansi_pengirim' => 'BKD Provinsi']);

        $this->halaman()
            ->searchTable('lomba')
            ->assertCanSeeTableRecords([$a])
            ->assertCanNotSeeTableRecords([$b])
            ->searchTable('BKD')
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a]);
    }

    public function test_petugas_yang_dicabut_dari_pengaturan_kehilangan_halaman_dan_aksi_tulis(): void
    {
        $this->actingAs($this->petugas)->get('/guru/surat-masuk')->assertOk();

        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->petugas_persuratan_ptk_ids = [];
        $pengaturan->save();
        $this->lupakanInstanceSuratKeluar();

        $this->get('/guru/surat-masuk')->assertForbidden();
    }
}
