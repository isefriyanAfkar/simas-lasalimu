<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\SidikDibuka;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\JenisDokumenBernomorPalsu;
use Tests\TestCase;

/**
 * Hook nomor opsional (JenisDokumenBernomor) pada DokumenResmiService::ajukan:
 * waktu dan tempat pemanggilan, urutan terhadap isiSaatIni, rollback bersama
 * transaksi ajukan, dan tidak adanya pemanggilan di aksi lain.
 */
class DokumenResmiBernomorTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $penyusun;

    private Ptk $hafida;

    private JenisDokumenBernomorPalsu $jenis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', config('app.timezone')));
        config(['app.url' => 'https://simas.sekolah.id']);

        $this->penyusun = User::factory()->create(['name' => 'Penyusun']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['nip' => '196501011990031001']);

        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $this->hafida->id;
        $pengaturan->save();

        $this->jenis = new JenisDokumenBernomorPalsu($this->penyusun->id);
        app(DaftarJenisDokumen::class)->daftarkan($this->jenis);
    }

    public function test_ajukan_memanggil_siapkan_nomor_sekali_di_luar_transaksi(): void
    {
        $dokumen = $this->draf();
        $dasar = DB::transactionLevel();

        $this->service()->ajukan($this->penyusun, $dokumen);

        $this->assertCount(1, $this->jenis->panggilanSiapkan);
        $this->assertSame($dasar, $this->jenis->panggilanSiapkan[0]['level']);
        $this->assertSame('2026-12-18', $this->jenis->panggilanSiapkan[0]['tanggal']);
    }

    public function test_ajukan_memanggil_beri_nomor_sekali_di_dalam_transaksi_dengan_sumber_dan_tanggal_hari_ini(): void
    {
        $dokumen = $this->draf(sumberId: 9);
        $dasar = DB::transactionLevel();

        $this->service()->ajukan($this->penyusun, $dokumen);

        $this->assertCount(1, $this->jenis->panggilanBeri);
        $this->assertGreaterThan($dasar, $this->jenis->panggilanBeri[0]['level']);
        $this->assertSame(9, $this->jenis->panggilanBeri[0]['sumber']);
        $this->assertSame('2026-12-18', $this->jenis->panggilanBeri[0]['tanggal']);
        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertSame(1, $this->jenis->jumlahTulisanNomor());
    }

    public function test_beri_nomor_dipanggil_sebelum_isi_saat_ini(): void
    {
        $dokumen = $this->draf();

        $this->service()->ajukan($this->penyusun, $dokumen);

        $this->assertSame([1], $this->jenis->nomorTerbacaSaatIsiSaatIni);
    }

    public function test_galat_isi_saat_ini_membatalkan_seluruh_ajukan_termasuk_tulisan_beri_nomor(): void
    {
        $dokumen = $this->draf();
        $this->jenis->tolakIsi = 'Roster belum terbit.';

        try {
            $this->service()->ajukan($this->penyusun, $dokumen);
            $this->fail('Ajukan seharusnya ditolak.');
        } catch (ValidationException) {
            // yang diperiksa: akibatnya pada data
        }

        $this->assertCount(1, $this->jenis->panggilanBeri);
        $this->assertSame(StatusDokumen::Draf, $dokumen->fresh()->status);
        $this->assertSame(0, $this->jenis->jumlahTulisanNomor());
    }

    public function test_galat_validasi_isian_sesudah_beri_nomor_membatalkan_tulisan_nomor(): void
    {
        $dokumen = $this->draf();
        DokumenResmi::query()->whereKey($dokumen->id)->update(['isian' => json_encode(['judul' => ' '])]);

        try {
            $this->service()->ajukan($this->penyusun, $dokumen->fresh());
            $this->fail('Ajukan seharusnya ditolak.');
        } catch (ValidationException) {
            // yang diperiksa: akibatnya pada data
        }

        $this->assertCount(1, $this->jenis->panggilanBeri);
        $this->assertSame(StatusDokumen::Draf, $dokumen->fresh()->status);
        $this->assertSame(0, $this->jenis->jumlahTulisanNomor());
    }

    public function test_ajukan_dokumen_bukan_draf_ditolak_sebelum_beri_nomor_dipanggil(): void
    {
        $dokumen = $this->draf();
        $this->service()->ajukan($this->penyusun, $dokumen);
        $this->jenis->panggilanBeri = [];
        $tulisanSebelumnya = $this->jenis->jumlahTulisanNomor();

        try {
            $this->service()->ajukan($this->penyusun, $dokumen);
            $this->fail('Ajukan ulang seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Draf', implode(' ', $e->errors()['status']));
        }

        $this->assertSame([], $this->jenis->panggilanBeri);
        $this->assertSame($tulisanSebelumnya, $this->jenis->jumlahTulisanNomor());
    }

    public function test_ubah_isian_setujui_tolak_dan_cabut_tidak_memanggil_hook_nomor(): void
    {
        $disetujui = $this->draf(sumberId: 1);
        $ditolak = $this->draf(sumberId: 2);
        $this->service()->ajukan($this->penyusun, $disetujui);
        $this->service()->ajukan($this->penyusun, $ditolak);
        $this->jenis->panggilanSiapkan = [];
        $this->jenis->panggilanBeri = [];
        $tulisan = $this->jenis->jumlahTulisanNomor();

        $this->service()->ubahIsian($this->penyusun, $disetujui->fresh(), ['judul' => 'Baru']);
        $this->bukaPdf($disetujui->fresh());
        $this->service()->setujui($this->hafida->user, $disetujui->fresh());
        $this->service()->ubahIsian($this->penyusun, $disetujui->fresh(), ['judul' => 'Baru lagi']);
        $this->bukaPdf($disetujui->fresh());
        $this->service()->setujui($this->hafida->user, $disetujui->fresh());
        $this->service()->cabut($this->hafida->user, $disetujui->fresh(), 'Salah.');
        $this->service()->tolak($this->hafida->user, $ditolak->fresh(), 'Perbaiki.');

        $this->assertSame([], $this->jenis->panggilanSiapkan);
        $this->assertSame([], $this->jenis->panggilanBeri);
        $this->assertSame($tulisan, $this->jenis->jumlahTulisanNomor());
        $this->assertSame(StatusDokumen::Dicabut, $disetujui->fresh()->status);
        $this->assertSame(StatusDokumen::Ditolak, $ditolak->fresh()->status);
    }

    private function service(): DokumenResmiService
    {
        return app(DokumenResmiService::class);
    }

    private function draf(int $sumberId = 7): DokumenResmi
    {
        return $this->service()->susun($this->penyusun, 'jenis-uji', $sumberId, ['judul' => 'Laporan A']);
    }

    /**
     * Meniru kepala sekolah membuka PDF: sidik pratinjau saat ini dicatat di sesi.
     */
    private function bukaPdf(DokumenResmi $dokumen): void
    {
        app(SidikDibuka::class)->catat($dokumen, $this->service()->pratinjau($dokumen)->sidik);
    }
}
