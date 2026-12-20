<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Filament\Guru\Pages\Perpustakaan\Denda;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Layar Denda di panel guru (/guru/denda): daftar tagihan denda, saringan
 * status (bawaan Belum dibayar) dan jenis, serta aksi Lunas dan Bebaskan
 * (alasan wajib). Aturannya diuji di DendaPenyelesaianServiceTest. Hari ini
 * dibekukan pada 21 Desember 2026.
 */
class DendaPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');
        Filament::setCurrentPanel('guru');

        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        Rombel::factory()->create(['tahun_ajaran_id' => $tahunAjaran->getKey()]);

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

        return Livewire::test(Denda::class);
    }

    public function test_halaman_bertanda_perpustakaan_saja(): void
    {
        $this->assertTrue(is_subclass_of(Denda::class, TerbukaBagiPetugasPerpustakaan::class));
        $this->assertFalse(is_subclass_of(Denda::class, TerbukaBagiPetugasPersuratan::class));
    }

    public function test_petugas_guru_dan_tendik_membuka_sedangkan_guru_biasa_tendik_biasa_dan_persuratan_ditolak(): void
    {
        $this->actingAs($this->petugas->user);
        $this->assertTrue(Denda::canAccess());
        $this->assertTrue(Denda::shouldRegisterNavigation());
        $this->get(Denda::getUrl(panel: 'guru'))->assertOk();

        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $this->petugas->getKey(), (int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
        $this->actingAs($tendik->user);
        $this->assertTrue(Denda::canAccess());
        $this->get(Denda::getUrl(panel: 'guru'))->assertOk();

        $this->actingAs(Ptk::factory()->create()->user);
        $this->assertFalse(Denda::canAccess());
        $this->get(Denda::getUrl(panel: 'guru'))->assertForbidden();

        $this->actingAs(Ptk::factory()->tendik()->create()->user);
        $this->assertFalse(Denda::canAccess());
        $this->get(Denda::getUrl(panel: 'guru'))->assertForbidden();

        $petugasSurat = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->actingAs($petugasSurat->user);
        $this->assertFalse(Denda::canAccess());
        $this->assertFalse(Denda::shouldRegisterNavigation());
        $this->get(Denda::getUrl(panel: 'guru'))->assertForbidden();
    }

    public function test_siswa_dan_wali_tidak_membuka_halaman(): void
    {
        $this->actingAs(Siswa::factory()->create()->user);
        $this->assertFalse(Denda::canAccess());

        $this->actingAs(User::factory()->create());
        $this->assertFalse(Denda::canAccess());
        $this->get(Denda::getUrl(panel: 'guru'))->assertForbidden();
    }

    public function test_bawaan_hanya_belum_dibayar_dan_saringan_status_serta_jenis_bekerja(): void
    {
        $belum = DendaPerpustakaan::factory()->create();
        $lunas = DendaPerpustakaan::factory()->create(['pinjaman_id' => Pinjaman::factory(), 'status' => StatusDenda::Lunas]);
        $hilang = DendaPerpustakaan::factory()->create(['pinjaman_id' => Pinjaman::factory(), 'jenis' => JenisDenda::Hilang, 'nominal' => 50000]);

        $this->halaman()
            ->assertCanSeeTableRecords([$belum, $hilang])
            ->assertCanNotSeeTableRecords([$lunas]);

        $this->halaman()
            ->filterTable('status', StatusDenda::Lunas->value)
            ->assertCanSeeTableRecords([$lunas])
            ->assertCanNotSeeTableRecords([$belum, $hilang]);

        $this->halaman()
            ->filterTable('jenis', JenisDenda::Hilang->value)
            ->assertCanSeeTableRecords([$hilang])
            ->assertCanNotSeeTableRecords([$belum, $lunas]);
    }

    public function test_baris_menampilkan_peminjam_judul_jenis_hari_dan_nominal(): void
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Santoso']))->create();
        $pinjaman = Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Fisika XI']), 'buku')->create(['jatuh_tempo' => '2026-12-10']);
        DendaPerpustakaan::factory()->for($pinjaman)->create(['jenis' => JenisDenda::Terlambat, 'jumlah_hari' => 4, 'nominal' => 4000]);

        $this->halaman()
            ->assertSee('Budi Santoso')
            ->assertSee('Fisika XI')
            ->assertSee('Terlambat')
            ->assertSee('Rp4.000')
            ->assertSee('Belum dibayar');
    }

    public function test_baris_pinjaman_ptk_menampilkan_nama_ptk(): void
    {
        $ptk = Ptk::factory()->create();
        $pinjaman = Pinjaman::factory()->untukPtk()->create(['ptk_id' => $ptk->getKey()]);
        DendaPerpustakaan::factory()->for($pinjaman)->create(['jenis' => JenisDenda::Hilang, 'nominal' => 50000]);

        $this->halaman()->assertSee($ptk->nama_lengkap)->assertSee('Rp50.000');
    }

    public function test_aksi_lunas_melunasi_tagihan(): void
    {
        $denda = DendaPerpustakaan::factory()->create();

        $this->halaman()->callAction(TestAction::make('lunasi')->table($denda));

        $segar = $denda->refresh();
        $this->assertSame(StatusDenda::Lunas, $segar->status);
        $this->assertSame($this->petugas->user->getKey(), $segar->diselesaikan_oleh);
    }

    public function test_aksi_bebaskan_menyimpan_alasan(): void
    {
        $denda = DendaPerpustakaan::factory()->create();

        $this->halaman()
            ->callAction(TestAction::make('bebaskan')->table($denda), data: ['alasan' => 'Keluarga tidak mampu'])
            ->assertHasNoFormErrors();

        $segar = $denda->refresh();
        $this->assertSame(StatusDenda::Dibebaskan, $segar->status);
        $this->assertSame('Keluarga tidak mampu', $segar->alasan_dibebaskan);
    }

    public function test_aksi_bebaskan_tanpa_alasan_ditolak_dan_status_tetap(): void
    {
        $denda = DendaPerpustakaan::factory()->create();

        $this->halaman()
            ->callAction(TestAction::make('bebaskan')->table($denda), data: ['alasan' => ''])
            ->assertHasFormErrors(['alasan' => 'required']);

        $this->halaman()
            ->callAction(TestAction::make('bebaskan')->table($denda), data: ['alasan' => '   ']);

        $this->assertSame(StatusDenda::BelumDibayar, $denda->refresh()->status);
    }

    public function test_aksi_tidak_tampil_untuk_tagihan_yang_sudah_selesai(): void
    {
        $lunas = DendaPerpustakaan::factory()->create(['status' => StatusDenda::Lunas]);

        $this->halaman()
            ->filterTable('status', StatusDenda::Lunas->value)
            ->assertActionHidden(TestAction::make('lunasi')->table($lunas))
            ->assertActionHidden(TestAction::make('bebaskan')->table($lunas));
    }

    public function test_pengguna_bukan_petugas_tidak_bisa_membuka_halaman_lewat_livewire(): void
    {
        $denda = DendaPerpustakaan::factory()->create();
        Filament::setCurrentPanel('guru');
        $this->actingAs(Ptk::factory()->create()->user);

        Livewire::test(Denda::class)->assertForbidden();

        $this->assertSame(StatusDenda::BelumDibayar, $denda->refresh()->status);
    }

    public function test_aksi_lunas_dan_bebaskan_ditolak_bila_status_petugas_dicabut_sesudah_halaman_dibuka(): void
    {
        $lunas = DendaPerpustakaan::factory()->create();
        $bebas = DendaPerpustakaan::factory()->create(['pinjaman_id' => Pinjaman::factory()]);

        $halaman = $this->halaman();

        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        foreach ([['lunasi', $lunas, []], ['bebaskan', $bebas, ['alasan' => 'Keluarga tidak mampu']]] as [$aksi, $tagihan, $data]) {
            try {
                $halaman->callAction(TestAction::make($aksi)->table($tagihan), data: $data);
                $this->fail('Aksi '.$aksi.' seharusnya ditolak sesudah status petugas dicabut.');
            } catch (AuthorizationException $exception) {
                $this->assertStringStartsWith('Hanya Petugas Perpustakaan yang boleh', $exception->getMessage());
            }
        }

        $this->assertSame(StatusDenda::BelumDibayar, $lunas->refresh()->status);
        $this->assertNull($lunas->diselesaikan_oleh);
        $this->assertSame(StatusDenda::BelumDibayar, $bebas->refresh()->status);
        $this->assertNull($bebas->alasan_dibebaskan);
    }

    /**
     * Halaman ber-tabel tidak merender wadah dialog sendiri; wadahnya keluar
     * dari render tabel (lihat CekTanggunganPageTest). Tabel harus selalu
     * dirender, juga saat kosong, supaya tombol Lunas dan Bebaskan membuka
     * dialog.
     */
    public function test_halaman_memuat_wadah_dialog_di_html_juga_saat_kosong(): void
    {
        $this->halaman()->assertSeeHtml('wire:partial="action-modals"');

        DendaPerpustakaan::factory()->create();

        $this->halaman()->assertSeeHtml('wire:partial="action-modals"');
    }
}
