<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\KodeSuratService;
use App\Domains\Persuratan\Services\SuratKeluarService;
use App\Filament\Guru\Pages\Persuratan\SusunSuratKeluar;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\MenyiapkanSuratKeluar;
use Tests\TestCase;

/**
 * Halaman Surat Keluar di panel guru (/guru/surat-keluar): hanya Petugas
 * Persuratan (guru maupun tendik). Layar menyusun, mengubah, mengajukan, dan
 * menyalin surat. Yang diuji adalah perilakunya: baris register, dokumen,
 * dan nomor yang terbentuk sesudah aksi di layar. Waktu dibekukan pada
 * 15 Januari 2026.
 */
class SusunSuratKeluarPageTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MenyiapkanSuratKeluar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanSuratKeluar();
        Filament::setCurrentPanel('guru');
    }

    private function halaman(): Testable
    {
        $this->actingAs($this->petugas);

        return Livewire::test(SusunSuratKeluar::class);
    }

    private function surat(): SuratKeluar
    {
        return app(SuratKeluarService::class)->susun($this->petugas, $this->isianSurat());
    }

    private function ditolak(): SuratKeluar
    {
        $surat = $this->surat();
        app(SuratKeluarService::class)->ajukan($this->petugas, $surat);
        app(DokumenResmiService::class)->tolak($this->kepala->user, $this->dokumenDari($surat), 'Nomor tujuan salah.');

        return $surat->refresh();
    }

    private function dicabut(): SuratKeluar
    {
        $surat = $this->surat();
        app(SuratKeluarService::class)->ajukan($this->petugas, $surat);
        $this->setujuiSebagaiKepala($surat);
        app(DokumenResmiService::class)->cabut($this->kepala->user, $this->dokumenDari($surat), 'Salah alamat.');

        return $surat->refresh();
    }

    public function test_tendik_petugas_membuka_halaman_dan_melihat_menunya(): void
    {
        $this->actingAs($this->petugas)->get('/guru/surat-keluar')->assertOk()->assertSeeText('Surat Keluar');
        $this->assertTrue(SusunSuratKeluar::shouldRegisterNavigation());
    }

    public function test_guru_yang_juga_petugas_membuka_halaman(): void
    {
        $guru = Ptk::factory()->create();
        $this->aturPetugas([(int) $this->ptkPetugas->id, (int) $guru->id]);

        $this->actingAs($guru->user)->get('/guru/surat-keluar')->assertOk();
    }

    public function test_selain_petugas_tidak_membuka_halaman_dan_tidak_melihat_menunya(): void
    {
        $akunLain = [
            'kepala sekolah' => $this->kepala->user,
            'operator' => User::factory()->operator()->create(),
            'super admin' => User::factory()->superAdmin()->create(),
            'guru biasa' => Ptk::factory()->create()->user,
            'tendik bukan petugas' => Ptk::factory()->tendik()->create()->user,
        ];

        foreach ($akunLain as $nama => $akun) {
            $this->actingAs($akun)->get('/guru/surat-keluar')->assertForbidden();
            $this->assertFalse(SusunSuratKeluar::shouldRegisterNavigation(), $nama);
            Livewire::test(SusunSuratKeluar::class)->assertForbidden();
        }
    }

    public function test_susun_lewat_layar_membuat_baris_register_dan_dokumen_draf(): void
    {
        $this->halaman()
            ->callAction('susun', $this->isianSurat(['hal' => 'Undangan rapat', 'alamat_penerima' => "Kepala Dinas\ndi Tempat", 'sifat' => 'penting']))
            ->assertHasNoFormErrors();

        $baris = SuratKeluar::query()->sole();
        $this->assertSame($this->kode->id, $baris->kode_surat_id);
        $this->assertSame('Undangan rapat', $baris->hal);
        $this->assertSame("Kepala Dinas\ndi Tempat", $baris->alamat_penerima);
        $this->assertSame('penting', $baris->sifat->value);
        $this->assertNull($baris->nomor);
        $this->assertSame(StatusDokumen::Draf, $this->dokumenDari($baris)->status);
        $this->assertSame($this->petugas->id, $baris->dibuat_oleh);
    }

    public function test_susun_dengan_isian_tak_sah_tampil_di_kolomnya_dan_tidak_menyimpan(): void
    {
        $this->halaman()
            ->callAction('susun', $this->isianSurat(['hal' => '']))
            ->assertHasFormErrors(['hal']);

        $this->assertSame(0, SuratKeluar::query()->count());
    }

    public function test_pilihan_kode_hanya_memuat_kode_aktif(): void
    {
        $nonaktif = KodeSurat::factory()->create(['kode' => '900', 'aktif' => false]);

        $this->halaman()
            ->mountAction('susun')
            ->assertSchemaStateSet(['sifat' => 'biasa'])
            ->fillForm(['kode_surat_id' => $nonaktif->id])
            ->callMountedAction()
            ->assertHasFormErrors(['kode_surat_id']);

        $this->assertSame(0, SuratKeluar::query()->count());
    }

    public function test_ubah_lewat_layar_menyamakan_kolom_salinan_register_dengan_isian(): void
    {
        $surat = $this->surat();
        $kodeLain = KodeSurat::factory()->create(['kode' => '800', 'nama' => 'Kesiswaan']);

        $this->halaman()
            ->callAction(TestAction::make('ubah')->table($surat), [
                'kode_surat_id' => $kodeLain->id,
                'hal' => '  Permohonan   data ',
                'alamat_penerima' => "Kepala BKD\nKendari",
                'isi' => 'Isi surat yang baru.',
                'lampiran' => '2 berkas',
                'sifat' => 'segera',
            ])
            ->assertHasNoFormErrors();

        $surat->refresh();
        $dokumen = $this->dokumenDari($surat);
        $this->assertSame($kodeLain->id, $surat->kode_surat_id);
        $this->assertSame('Permohonan data', $surat->hal);
        $this->assertSame("Kepala BKD\nKendari", $surat->alamat_penerima);
        $this->assertSame('segera', $surat->sifat->value);
        $this->assertSame($kodeLain->id, $dokumen->isian['kode_surat_id']);
        $this->assertSame('Permohonan data', $dokumen->isian['hal']);
        $this->assertSame("Kepala BKD\nKendari", $dokumen->isian['alamat_penerima']);
        $this->assertSame('segera', $dokumen->isian['sifat']);
        $this->assertSame('Isi surat yang baru.', $dokumen->isian['isi']);
        $this->assertSame('2 berkas', $dokumen->isian['lampiran']);
    }

    public function test_formulir_ubah_terisi_dari_isian_dokumen(): void
    {
        $surat = $this->surat();

        $this->halaman()
            ->mountAction(TestAction::make('ubah')->table($surat))
            ->assertSchemaStateSet([
                'kode_surat_id' => $this->kode->id,
                'hal' => 'Undangan rapat dinas',
                'isi' => "Dengan hormat,\n\nKami mengundang Bapak/Ibu pada rapat dinas.\n\nTerima kasih.",
                'lampiran' => '1 berkas',
                'sifat' => 'biasa',
            ]);
    }

    public function test_ajukan_lewat_layar_memberi_nomor_dan_menunggu_persetujuan(): void
    {
        $surat = $this->surat();

        $this->halaman()
            ->callAction(TestAction::make('ajukan')->table($surat))
            ->assertNotified('Surat diajukan ke kepala sekolah. Nomor surat: 421.3/001/I/2026');

        $surat->refresh();
        $this->assertSame('421.3/001/I/2026', $surat->nomor);
        $this->assertSame(StatusDokumen::Menunggu, $this->dokumenDari($surat)->status);
    }

    public function test_dua_surat_diajukan_berurutan_bernomor_001_lalu_002(): void
    {
        $pertama = $this->surat();
        $kedua = $this->surat();

        $halaman = $this->halaman();
        $halaman->callAction(TestAction::make('ajukan')->table($pertama));
        $halaman->callAction(TestAction::make('ajukan')->table($kedua));

        $this->assertSame('421.3/001/I/2026', $pertama->refresh()->nomor);
        $this->assertSame('421.3/002/I/2026', $kedua->refresh()->nomor);
    }

    public function test_ajukan_dengan_kode_yang_sudah_nonaktif_ditolak_dengan_pesan_di_layar(): void
    {
        $surat = $this->surat();
        app(KodeSuratService::class)->nonaktifkan(User::factory()->operator()->create(), $this->kode);

        $this->halaman()
            ->callAction(TestAction::make('ajukan')->table($surat))
            ->assertNotified('Kode surat 421.3 sudah tidak aktif. Pilih kode surat yang aktif.');

        $this->assertNull($surat->refresh()->nomor);
        $this->assertSame(StatusDokumen::Draf, $this->dokumenDari($surat)->status);
    }

    public function test_aksi_ubah_dan_ajukan_hanya_untuk_draf(): void
    {
        $draf = $this->surat();
        $menunggu = $this->surat();
        app(SuratKeluarService::class)->ajukan($this->petugas, $menunggu);

        $halaman = $this->halaman()->filterTable('status', '');

        $halaman->assertActionVisible(TestAction::make('ubah')->table($draf))
            ->assertActionVisible(TestAction::make('ajukan')->table($draf))
            ->assertActionHidden(TestAction::make('ubah')->table($menunggu))
            ->assertActionHidden(TestAction::make('ajukan')->table($menunggu));
    }

    public function test_salin_ke_draf_baru_tersedia_untuk_ditolak_dan_dicabut_saja(): void
    {
        $draf = $this->surat();
        $menunggu = $this->surat();
        app(SuratKeluarService::class)->ajukan($this->petugas, $menunggu);
        $disetujui = $this->surat();
        app(SuratKeluarService::class)->ajukan($this->petugas, $disetujui);
        $this->setujuiSebagaiKepala($disetujui);
        $ditolak = $this->ditolak();
        $dicabut = $this->dicabut();

        $halaman = $this->halaman()->filterTable('status', '');

        foreach ([$ditolak, $dicabut] as $baris) {
            $halaman->assertActionVisible(TestAction::make('salin')->table($baris));
        }

        foreach ([$draf, $menunggu, $disetujui] as $baris) {
            $halaman->assertActionHidden(TestAction::make('salin')->table($baris));
        }
    }

    public function test_salin_dari_ditolak_dan_dicabut_membuat_draf_baru_tanpa_nomor(): void
    {
        foreach ([$this->ditolak(), $this->dicabut()] as $lama) {
            $jumlahSebelum = SuratKeluar::query()->count();

            $this->halaman()
                ->filterTable('status', '')
                ->callAction(TestAction::make('salin')->table($lama))
                ->assertNotified('Surat disalin ke draf baru. Nomor diberikan saat diajukan.');

            $baru = SuratKeluar::query()->latest('id')->firstOrFail();
            $this->assertSame($jumlahSebelum + 1, SuratKeluar::query()->count());
            $this->assertNotSame($lama->id, $baru->id);
            $this->assertNull($baru->nomor);
            $this->assertSame($lama->hal, $baru->hal);
            $this->assertSame(StatusDokumen::Draf, $this->dokumenDari($baru)->status);
            $this->assertNotNull($lama->refresh()->nomor);
        }
    }

    public function test_salin_dengan_kode_nonaktif_ditolak_dengan_pesan_di_layar(): void
    {
        $ditolak = $this->ditolak();
        app(KodeSuratService::class)->nonaktifkan(User::factory()->operator()->create(), $this->kode);

        $this->halaman()
            ->filterTable('status', '')
            ->callAction(TestAction::make('salin')->table($ditolak))
            ->assertNotified('Kode surat 421.3 sudah tidak aktif. Salinan tidak dibuat; susun surat baru dan pilih kode surat yang aktif.');

        $this->assertSame(1, SuratKeluar::query()->count());
    }

    public function test_tabel_bawaan_menampilkan_draf_dan_filter_status_mengganti_tampilan(): void
    {
        $draf = $this->surat();
        $menunggu = $this->surat();
        app(SuratKeluarService::class)->ajukan($this->petugas, $menunggu);

        $this->halaman()
            ->assertCanSeeTableRecords([$draf])
            ->assertCanNotSeeTableRecords([$menunggu])
            ->filterTable('status', StatusDokumen::Menunggu->value)
            ->assertCanSeeTableRecords([$menunggu])
            ->assertCanNotSeeTableRecords([$draf])
            ->filterTable('status', '')
            ->assertCanSeeTableRecords([$draf, $menunggu]);
    }

    public function test_status_ditolak_dan_dicabut_tampil_tidak_terpakai_dengan_catatan(): void
    {
        $ditolak = $this->ditolak();
        $dicabut = $this->dicabut();

        $this->halaman()
            ->filterTable('status', '')
            ->assertTableColumnStateSet('status_label', 'Ditolak (tidak terpakai)', $ditolak)
            ->assertTableColumnStateSet('status_label', 'Dicabut (tidak terpakai)', $dicabut)
            ->assertTableColumnStateSet('keterangan', 'Catatan: Nomor tujuan salah.', $ditolak);
    }

    /**
     * @param  list<int>  $idPtk
     */
    private function aturPetugas(array $idPtk): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->petugas_persuratan_ptk_ids = $idPtk;
        $pengaturan->save();
        $this->lupakanInstanceSuratKeluar();
    }
}
