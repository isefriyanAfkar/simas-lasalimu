<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Filament\Guru\Pages\Perpustakaan\CekTanggungan;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Layar Cek tanggungan di panel guru (/guru/cek-tanggungan): petugas
 * memindai kartu atau mencari nama, lalu melihat pinjaman yang belum
 * kembali milik orang itu. Siswa yang sudah keluar bisa dicari lewat nama.
 * Hari ini dibekukan pada 21 Desember 2026.
 */
class CekTanggunganPageTest extends TestCase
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

        return Livewire::test(CekTanggungan::class);
    }

    public function test_halaman_bertanda_perpustakaan_saja(): void
    {
        $this->assertTrue(is_subclass_of(CekTanggungan::class, TerbukaBagiPetugasPerpustakaan::class));
        $this->assertFalse(is_subclass_of(CekTanggungan::class, TerbukaBagiPetugasPersuratan::class));
    }

    public function test_petugas_membuka_dan_guru_biasa_serta_petugas_persuratan_ditolak(): void
    {
        $this->actingAs($this->petugas->user);
        $this->assertTrue(CekTanggungan::canAccess());
        $this->get(CekTanggungan::getUrl(panel: 'guru'))->assertOk();

        $this->actingAs(Ptk::factory()->create()->user);
        $this->assertFalse(CekTanggungan::canAccess());
        $this->get(CekTanggungan::getUrl(panel: 'guru'))->assertForbidden();

        $petugasSurat = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->actingAs($petugasSurat->user);
        $this->assertFalse(CekTanggungan::canAccess());
        $this->assertFalse(CekTanggungan::shouldRegisterNavigation());
        $this->get(CekTanggungan::getUrl(panel: 'guru'))->assertForbidden();
    }

    public function test_cek_lewat_kartu_menampilkan_pinjaman_orang_itu_saja(): void
    {
        $siswa = Siswa::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $milik = Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Matematika X']), 'buku')->create(['jatuh_tempo' => '2027-01-03']);
        $sudahKembali = Pinjaman::factory()->for($siswa)->kembali()->create();
        $orangLain = Pinjaman::factory()->create();

        $this->halaman()
            ->callAction('cek', data: ['kartu' => $kartu->kode])
            ->assertHasNoFormErrors()
            ->assertCanSeeTableRecords([$milik])
            ->assertCanNotSeeTableRecords([$sudahKembali, $orangLain])
            ->assertSee('1 buku belum dikembalikan: Matematika X (jatuh tempo 3 Januari 2027).');
    }

    public function test_cek_lewat_nama_siswa_yang_sudah_lulus(): void
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Lulusan']))->create(['status' => StatusSiswa::Lulus, 'tanggal_keluar' => '2026-06-20', 'keterangan_keluar' => 'Lulus']);
        $milik = Pinjaman::factory()->for($siswa)->create();

        $this->halaman()
            ->callAction('cek', data: ['peminjam' => 'siswa:'.$siswa->getKey()])
            ->assertHasNoFormErrors()
            ->assertCanSeeTableRecords([$milik])
            ->assertSee('Budi Lulusan');
    }

    public function test_cek_ptk_dan_tanpa_tanggungan(): void
    {
        $ptk = Ptk::factory()->create();

        $this->halaman()
            ->callAction('cek', data: ['peminjam' => 'ptk:'.$ptk->getKey()])
            ->assertHasNoFormErrors()
            ->assertSee('Tidak ada tanggungan perpustakaan.');
    }

    /**
     * Halaman ber-tabel tidak merender wadah dialog sendiri (page/index.blade.php:
     * "! ($this instanceof HasTable)"); wadah itu keluar dari render tabel.
     * Tanpa wadah di DOM, jawaban mountAction tidak punya tempat dan tombol
     * tidak membuka dialog. callAction tidak membutuhkan DOM, jadi hanya
     * pemeriksaan HTML ini yang menangkapnya.
     */
    public function test_halaman_sebelum_cek_memuat_wadah_dialog_di_html(): void
    {
        $this->halaman()
            ->assertSeeHtml('wire:partial="action-modals"')
            ->assertSee('Pindai kartu atau cari nama peminjam untuk melihat tanggungan perpustakaannya.');
    }

    public function test_halaman_sesudah_cek_tetap_memuat_wadah_dialog_dan_hasil(): void
    {
        $siswa = Siswa::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Fisika XI']), 'buku')->create(['jatuh_tempo' => '2027-01-03']);

        $this->halaman()
            ->callAction('cek', data: ['kartu' => $kartu->kode])
            ->assertSeeHtml('wire:partial="action-modals"')
            ->assertSee('Fisika XI')
            ->assertDontSee('Pindai kartu atau cari nama peminjam untuk melihat tanggungan perpustakaannya.');
    }

    public function test_kartu_nonaktif_dan_isian_kosong_ditolak_di_kolom_kartu(): void
    {
        $nonaktif = KartuPresensi::factory()->nonaktif()->create();

        $this->halaman()
            ->callAction('cek', data: ['kartu' => $nonaktif->kode])
            ->assertHasFormErrors(['kartu']);

        $this->halaman()
            ->callAction('cek', data: ['kartu' => ''])
            ->assertHasFormErrors(['kartu']);
    }
}
