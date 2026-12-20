<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Filament\Guru\Pages\Perpustakaan\BelumKembali;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Layar Belum Kembali di panel guru (/guru/belum-kembali): siapa yang
 * membukanya, daftar pinjaman yang belum kembali (siswa dan PTK, semua
 * tahun ajaran), saringan, dan aksi Kembali, Kembali rusak, Hilang, serta
 * Batal kembali pada tampilan "dikembalikan hari ini". Aturannya diuji di
 * PengembalianServiceTest dan PinjamanTerbukaTest. Hari ini dibekukan pada
 * 21 Desember 2026.
 */
class BelumKembaliPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $petugas;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');
        Filament::setCurrentPanel('guru');

        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $tahunAjaran->getKey()]);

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

        return Livewire::test(BelumKembali::class);
    }

    public function test_halaman_bertanda_perpustakaan_saja(): void
    {
        $this->assertTrue(is_subclass_of(BelumKembali::class, TerbukaBagiPetugasPerpustakaan::class));
        $this->assertFalse(is_subclass_of(BelumKembali::class, TerbukaBagiPetugasPersuratan::class));
    }

    public function test_petugas_membuka_dan_guru_biasa_serta_petugas_persuratan_ditolak(): void
    {
        $this->actingAs($this->petugas->user);
        $this->assertTrue(BelumKembali::canAccess());
        $this->get(BelumKembali::getUrl(panel: 'guru'))->assertOk();

        $this->actingAs(Ptk::factory()->create()->user);
        $this->assertFalse(BelumKembali::canAccess());
        $this->get(BelumKembali::getUrl(panel: 'guru'))->assertForbidden();

        $petugasSurat = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->actingAs($petugasSurat->user);
        $this->assertFalse(BelumKembali::canAccess());
        $this->assertFalse(BelumKembali::shouldRegisterNavigation());
        $this->get(BelumKembali::getUrl(panel: 'guru'))->assertForbidden();
    }

    public function test_daftar_memuat_yang_dipinjam_dan_tidak_yang_sudah_kembali_atau_hilang(): void
    {
        $siswa = Pinjaman::factory()->create(['rombel_id' => $this->rombel->getKey(), 'tahun_ajaran_id' => $this->rombel->tahun_ajaran_id]);
        $ptk = Pinjaman::factory()->untukPtk()->create();
        $kembali = Pinjaman::factory()->kembali()->create();
        $hilang = Pinjaman::factory()->hilang()->create();

        $this->halaman()
            ->assertCanSeeTableRecords([$siswa, $ptk])
            ->assertCanNotSeeTableRecords([$kembali, $hilang]);
    }

    public function test_saringan_jenis_dan_lewat_jatuh_tempo(): void
    {
        $perorangan = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-28']);
        $massal = Pinjaman::factory()->create(['jenis' => JenisPinjaman::SiswaMassal, 'jatuh_tempo' => '2026-12-28']);
        $ptk = Pinjaman::factory()->untukPtk()->create(['jatuh_tempo' => '2026-12-28']);
        $lewat = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-14']);

        $this->halaman()
            ->filterTable('jenis', JenisPinjaman::Ptk->value)
            ->assertCanSeeTableRecords([$ptk])
            ->assertCanNotSeeTableRecords([$perorangan, $massal, $lewat]);

        $this->halaman()
            ->filterTable('lewat_jatuh_tempo', true)
            ->assertCanSeeTableRecords([$lewat])
            ->assertCanNotSeeTableRecords([$perorangan, $massal, $ptk]);
    }

    public function test_aksi_kembali_dan_kembali_rusak(): void
    {
        $baik = Pinjaman::factory()->create();
        $rusak = Pinjaman::factory()->create();

        $this->halaman()->callAction(TestAction::make('kembali')->table($baik));
        $this->halaman()->callAction(TestAction::make('kembaliRusak')->table($rusak));

        $this->assertSame(KondisiKembali::Baik, $baik->refresh()->kondisi_kembali);
        $this->assertSame(KondisiKembali::Rusak, $rusak->refresh()->kondisi_kembali);
        $this->assertSame(StatusPinjaman::Kembali, $rusak->status);
    }

    public function test_aksi_hilang_menyatakan_hilang(): void
    {
        $pinjaman = Pinjaman::factory()->create();

        $this->halaman()->callAction(TestAction::make('hilang')->table($pinjaman));

        $this->assertSame(StatusPinjaman::Hilang, $pinjaman->refresh()->status);
    }

    public function test_tampilan_dikembalikan_hari_ini_dan_batal_kembali(): void
    {
        $hariIni = Pinjaman::factory()->kembali('2026-12-21')->create();
        $kemarin = Pinjaman::factory()->kembali('2026-12-20')->create();
        $dipinjam = Pinjaman::factory()->create();

        $halaman = $this->halaman()
            ->set('tampilan', BelumKembali::TAMPILAN_HARI_INI)
            ->assertCanSeeTableRecords([$hariIni])
            ->assertCanNotSeeTableRecords([$kemarin, $dipinjam]);

        $halaman->callAction(TestAction::make('batalKembali')->table($hariIni));

        $this->assertSame(StatusPinjaman::Dipinjam, $hariIni->refresh()->status);
    }

    public function test_aksi_penutupan_tersembunyi_di_tampilan_hari_ini_dan_batal_tersembunyi_di_belum_kembali(): void
    {
        $dipinjam = Pinjaman::factory()->create();
        $hariIni = Pinjaman::factory()->kembali('2026-12-21')->create();

        $this->halaman()
            ->assertActionVisible(TestAction::make('kembali')->table($dipinjam))
            ->assertActionHidden(TestAction::make('batalKembali')->table($dipinjam));

        $this->halaman()
            ->set('tampilan', BelumKembali::TAMPILAN_HARI_INI)
            ->assertActionVisible(TestAction::make('batalKembali')->table($hariIni))
            ->assertActionHidden(TestAction::make('kembali')->table($hariIni));
    }
}
