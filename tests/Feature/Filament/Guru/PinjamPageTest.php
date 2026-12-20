<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Filament\Guru\Pages\Perpustakaan\Pinjam;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Layar Pinjam di panel guru (/guru/pinjam): siapa yang membukanya, daftar
 * pinjaman hari ini, dan aksi Pinjam yang memanggil PeminjamanService
 * (pindai kartu siswa atau PTK, judul dipilih lewat pencarian). Aturannya
 * diuji di PeminjamanServiceTest. Hari ini dibekukan pada 21 Desember 2026.
 */
class PinjamPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $petugas;

    private TahunAjaran $tahunAjaran;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');
        Filament::setCurrentPanel('guru');

        $this->tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $this->tahunAjaran);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->getKey()]);

        $this->petugas = Ptk::factory()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $this->petugas->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
    }

    private function halaman(): Testable
    {
        Filament::setCurrentPanel('guru');
        $this->actingAs($this->petugas->user);

        return Livewire::test(Pinjam::class);
    }

    private function siswaBerkartu(): KartuPresensi
    {
        $siswa = Siswa::factory()->create();
        $siswa->penempatanRombel()->create(['rombel_id' => $this->rombel->getKey(), 'tahun_ajaran_id' => $this->tahunAjaran->getKey()]);

        return KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
    }

    public function test_halaman_bertanda_perpustakaan_saja(): void
    {
        $this->assertTrue(is_subclass_of(Pinjam::class, TerbukaBagiPetugasPerpustakaan::class));
        $this->assertFalse(is_subclass_of(Pinjam::class, TerbukaBagiPetugasPersuratan::class));
    }

    public function test_petugas_membuka_dan_guru_biasa_serta_petugas_persuratan_ditolak(): void
    {
        $this->actingAs($this->petugas->user);
        $this->assertTrue(Pinjam::canAccess());
        $this->get(Pinjam::getUrl(panel: 'guru'))->assertOk();

        $this->actingAs(Ptk::factory()->create()->user);
        $this->assertFalse(Pinjam::canAccess());
        $this->get(Pinjam::getUrl(panel: 'guru'))->assertForbidden();

        $petugasSurat = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->actingAs($petugasSurat->user);
        $this->assertFalse(Pinjam::canAccess());
        $this->assertFalse(Pinjam::shouldRegisterNavigation());
        $this->get(Pinjam::getUrl(panel: 'guru'))->assertForbidden();
    }

    public function test_halaman_memuat_skrip_kamera_bersama_dan_skrip_pinjam(): void
    {
        $this->actingAs($this->petugas->user);

        $this->get(Pinjam::getUrl(panel: 'guru'))
            ->assertOk()
            ->assertSee('window.kameraQr = function', false)
            ->assertSee('window.pinjamKamera = function', false);
    }

    public function test_modal_pinjam_memuat_kamera_berdampingan_dengan_kolom_kartu(): void
    {
        $this->halaman()
            ->mountAction('pinjam')
            ->assertSchemaComponentExists('kamera', 'mountedActionSchema0')
            ->assertSchemaComponentExists('kartu', 'mountedActionSchema0');
    }

    public function test_kamera_mengisi_kolom_kartu_di_jalur_state_dialog(): void
    {
        $halaman = $this->halaman()->mountAction('pinjam');
        $komponen = $halaman->instance()->getSchema('mountedActionSchema0')->getComponent('kamera');

        $this->assertSame('mountedActions.0.data.kartu', $komponen->getViewData()['jalurKartu']);
    }

    public function test_daftar_memuat_pinjaman_hari_ini_saja(): void
    {
        $hariIni = Pinjaman::factory()->create(['tanggal_pinjam' => '2026-12-21', 'jatuh_tempo' => '2026-12-28']);
        $kemarin = Pinjaman::factory()->create(['tanggal_pinjam' => '2026-12-20', 'jatuh_tempo' => '2026-12-27']);

        $this->halaman()
            ->assertCanSeeTableRecords([$hariIni])
            ->assertCanNotSeeTableRecords([$kemarin]);
    }

    public function test_aksi_pinjam_dengan_kartu_siswa_mencatat_pinjaman(): void
    {
        $kartu = $this->siswaBerkartu();
        $buku = Buku::factory()->total(5)->create();

        $this->halaman()
            ->callAction('pinjam', ['kartu' => $kartu->kode, 'buku_id' => $buku->getKey(), 'jatuh_tempo' => null])
            ->assertHasNoFormErrors();

        $pinjaman = Pinjaman::query()->firstOrFail();
        $this->assertSame($kartu->siswa_id, $pinjaman->siswa_id);
        $this->assertSame($buku->getKey(), $pinjaman->buku_id);
        $this->assertSame('2026-12-28', $pinjaman->jatuh_tempo->toDateString());
    }

    public function test_aksi_pinjam_dengan_kartu_ptk_dan_jatuh_tempo_diperpendek(): void
    {
        $ptk = Ptk::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptk->getKey()]);
        $buku = Buku::factory()->bukuGuru()->create();

        $this->halaman()
            ->callAction('pinjam', ['kartu' => $kartu->kode, 'buku_id' => $buku->getKey(), 'jatuh_tempo' => '2027-01-15'])
            ->assertHasNoFormErrors();

        $pinjaman = Pinjaman::query()->firstOrFail();
        $this->assertSame($ptk->getKey(), $pinjaman->ptk_id);
        $this->assertSame('2027-01-15', $pinjaman->jatuh_tempo->toDateString());
    }

    public function test_kartu_nonaktif_menampilkan_pesan_di_kolom_kartu(): void
    {
        $kartu = KartuPresensi::factory()->nonaktif()->create();
        $buku = Buku::factory()->create();

        $this->halaman()
            ->callAction('pinjam', ['kartu' => $kartu->kode, 'buku_id' => $buku->getKey(), 'jatuh_tempo' => null])
            ->assertHasFormErrors(['kartu']);

        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_jatuh_tempo_melebihi_batas_menampilkan_pesan_di_kolom_jatuh_tempo(): void
    {
        $kartu = $this->siswaBerkartu();
        $buku = Buku::factory()->create();

        $this->halaman()
            ->callAction('pinjam', ['kartu' => $kartu->kode, 'buku_id' => $buku->getKey(), 'jatuh_tempo' => '2026-12-30'])
            ->assertHasFormErrors(['jatuh_tempo']);

        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_stok_tidak_cukup_tetap_mencatat_pinjaman(): void
    {
        $kartu = $this->siswaBerkartu();
        $buku = Buku::factory()->total(0)->create();

        $this->halaman()
            ->callAction('pinjam', ['kartu' => $kartu->kode, 'buku_id' => $buku->getKey(), 'jatuh_tempo' => null])
            ->assertHasNoFormErrors();

        $this->assertSame(1, Pinjaman::query()->count());
    }
}
