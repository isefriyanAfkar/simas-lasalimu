<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\SuratKeluarService;
use App\Filament\Guru\Pages\Persuratan\RegisterSuratKeluar;
use App\Filament\Pages\LihatRegisterSuratKeluar;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\MenyiapkanSuratKeluar;
use Tests\TestCase;

/**
 * Register surat keluar: satu tabel bersama, dua halaman. Di panel guru
 * (/guru/register-surat-keluar) untuk petugas dan kepala sekolah; di panel
 * admin (/admin/register-surat-keluar) untuk operator dan super admin.
 * Hanya baris bernomor; Ditolak dan Dicabut tampil "tidak terpakai"; tanpa
 * aksi tulis dan tanpa ekspor.
 */
class RegisterSuratKeluarPageTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MenyiapkanSuratKeluar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanSuratKeluar();
    }

    private function halamanGuru(User $akun): Testable
    {
        Filament::setCurrentPanel('guru');
        $this->actingAs($akun);

        return Livewire::test(RegisterSuratKeluar::class);
    }

    private function halamanAdmin(User $akun): Testable
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($akun);

        return Livewire::test(LihatRegisterSuratKeluar::class);
    }

    private function bernomor(string $hal = 'Undangan rapat dinas', bool $diajukan = true): SuratKeluar
    {
        $surat = app(SuratKeluarService::class)->susun($this->petugas, $this->isianSurat(['hal' => $hal]));

        if ($diajukan) {
            app(SuratKeluarService::class)->ajukan($this->petugas, $surat);
        }

        return $surat->refresh();
    }

    public function test_petugas_dan_kepala_sekolah_membuka_register_di_panel_guru(): void
    {
        foreach ([$this->petugas, $this->kepala->user] as $akun) {
            $this->actingAs($akun)->get('/guru/register-surat-keluar')->assertOk()->assertSeeText('Register Surat Keluar');
            $this->assertTrue(RegisterSuratKeluar::shouldRegisterNavigation());
        }
    }

    public function test_guru_biasa_dan_tendik_bukan_petugas_ditolak_di_panel_guru(): void
    {
        foreach ([Ptk::factory()->create()->user, Ptk::factory()->tendik()->create()->user] as $akun) {
            $this->actingAs($akun)->get('/guru/register-surat-keluar')->assertForbidden();
            $this->assertFalse(RegisterSuratKeluar::shouldRegisterNavigation());
            Livewire::test(RegisterSuratKeluar::class)->assertForbidden();
        }
    }

    public function test_operator_dan_super_admin_membuka_register_di_panel_admin_seperti_operator(): void
    {
        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get('/admin/register-surat-keluar')->assertOk()->assertSeeText('Register Surat Keluar');
        }
    }

    public function test_guru_dan_petugas_tidak_membuka_register_admin(): void
    {
        foreach ([$this->petugas, Ptk::factory()->create()->user] as $akun) {
            $this->actingAs($akun)->get('/admin/register-surat-keluar')->assertForbidden();
        }

        Filament::setCurrentPanel('admin');
        $this->actingAs($this->petugas);
        $this->assertFalse(LihatRegisterSuratKeluar::canAccess());
    }

    public function test_hanya_baris_bernomor_tampil_di_register(): void
    {
        $draf = $this->bernomor('Masih draf', diajukan: false);
        $menunggu = $this->bernomor('Sudah diajukan');

        $this->halamanGuru($this->petugas)
            ->assertCanSeeTableRecords([$menunggu])
            ->assertCanNotSeeTableRecords([$draf]);

        $this->halamanAdmin(User::factory()->operator()->create())
            ->assertCanSeeTableRecords([$menunggu])
            ->assertCanNotSeeTableRecords([$draf]);
    }

    public function test_kolom_register_memuat_nomor_urut_tanggal_nomor_surat_penerima_hal_dan_status(): void
    {
        $surat = $this->bernomor('Undangan rapat dinas');

        $this->halamanGuru($this->kepala->user)
            ->assertTableColumnStateSet('urut', 1, $surat)
            ->assertTableColumnStateSet('nomor', '421.3/001/I/2026', $surat)
            ->assertTableColumnFormattedStateSet('tanggal_nomor', '15 Jan 2026', $surat)
            ->assertTableColumnStateSet('hal', 'Undangan rapat dinas', $surat)
            ->assertTableColumnStateSet('alamat_penerima', "Yth. Kepala Dinas Pendidikan\ndi Tempat", $surat)
            ->assertTableColumnStateSet('status_label', 'Menunggu persetujuan', $surat);
    }

    public function test_status_ditolak_dan_dicabut_tampil_tidak_terpakai(): void
    {
        $ditolak = $this->bernomor('Akan ditolak');
        app(DokumenResmiService::class)->tolak($this->kepala->user, $this->dokumenDari($ditolak), 'Salah tujuan.');
        $dicabut = $this->bernomor('Akan dicabut');
        $this->setujuiSebagaiKepala($dicabut);
        app(DokumenResmiService::class)->cabut($this->kepala->user, $this->dokumenDari($dicabut), 'Salah isi.');
        $disetujui = $this->bernomor('Disetujui');
        $this->setujuiSebagaiKepala($disetujui);

        foreach ([$this->halamanGuru($this->petugas), $this->halamanAdmin(User::factory()->superAdmin()->create())] as $halaman) {
            $halaman
                ->assertTableColumnStateSet('status_label', 'Ditolak (tidak terpakai)', $ditolak)
                ->assertTableColumnStateSet('status_label', 'Dicabut (tidak terpakai)', $dicabut)
                ->assertTableColumnStateSet('status_label', 'Disetujui', $disetujui);
        }
    }

    public function test_filter_status_menyaring_menurut_status_dokumen(): void
    {
        $menunggu = $this->bernomor('Menunggu');
        $disetujui = $this->bernomor('Disetujui');
        $this->setujuiSebagaiKepala($disetujui);

        $this->halamanGuru($this->petugas)
            ->filterTable('status', StatusDokumen::Disetujui->value)
            ->assertCanSeeTableRecords([$disetujui])
            ->assertCanNotSeeTableRecords([$menunggu]);
    }

    public function test_filter_kode_dan_tahun(): void
    {
        $kodeLain = KodeSurat::factory()->create(['kode' => '800']);
        $lama = SuratKeluar::factory()->bernomor(2025, 7, '800/007/XII/2025', '2025-12-30')->create(['kode_surat_id' => $kodeLain->id, 'dibuat_oleh' => $this->petugas->id]);
        $baru = $this->bernomor('Tahun ini');

        $halaman = $this->halamanGuru($this->petugas);

        $halaman->filterTable('kode_surat_id', $kodeLain->id)
            ->assertCanSeeTableRecords([$lama])
            ->assertCanNotSeeTableRecords([$baru]);

        $this->halamanGuru($this->petugas)
            ->filterTable('tahun', 2026)
            ->assertCanSeeTableRecords([$baru])
            ->assertCanNotSeeTableRecords([$lama]);
    }

    public function test_cari_menurut_hal_dan_alamat_penerima(): void
    {
        $a = $this->bernomor('Undangan lomba');
        $b = SuratKeluar::factory()->bernomor(2026, 9, '421.3/009/I/2026', '2026-01-10')->create([
            'kode_surat_id' => $this->kode->id,
            'hal' => 'Permohonan data',
            'alamat_penerima' => 'Kepala BKD Provinsi',
            'dibuat_oleh' => $this->petugas->id,
        ]);

        $this->halamanGuru($this->petugas)
            ->searchTable('lomba')
            ->assertCanSeeTableRecords([$a])
            ->assertCanNotSeeTableRecords([$b])
            ->searchTable('BKD')
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a]);
    }

    public function test_register_tidak_punya_aksi_tulis_atau_ekspor(): void
    {
        $surat = $this->bernomor();

        foreach ([$this->halamanGuru($this->petugas), $this->halamanAdmin(User::factory()->operator()->create())] as $halaman) {
            $this->assertSame([], $halaman->instance()->getTable()->getFlatRecordActions());
            $this->assertSame([], $halaman->instance()->getTable()->getFlatBulkActions());
            $this->assertSame([], $halaman->instance()->getCachedHeaderActions());
        }

        $this->assertNotNull($surat);
    }
}
