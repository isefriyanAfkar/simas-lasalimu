<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Enums\JenisBuku;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Filament\Guru\Pages\Perpustakaan\DaftarBuku;
use App\Filament\Guru\Pages\Persuratan\RegisterSuratKeluar;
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
 * Layar Daftar Buku di panel guru (/guru/daftar-buku): siapa yang
 * membukanya, baris yang terbentuk atau berubah sesudah aksi di layar, dan
 * peringatan stok minus. Aturannya diuji di BukuServiceTest dan StokBukuTest.
 */
class DaftarBukuPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('guru');

        $this->petugas = Ptk::factory()->create();
        $this->aturPetugas([(int) $this->petugas->getKey()]);
    }

    /**
     * @param  list<int>  $idPtk
     */
    private function aturPetugas(array $idPtk): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = $idPtk;
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
    }

    private function halaman(?User $akun = null): Testable
    {
        Filament::setCurrentPanel('guru');
        $this->actingAs($akun ?? $this->petugas->user);

        return Livewire::test(DaftarBuku::class);
    }

    /**
     * @param  array<string, mixed>  $ubah
     * @return array<string, mixed>
     */
    private function isian(array $ubah = []): array
    {
        return array_merge([
            'judul' => 'Matematika Kelas VII',
            'pengarang' => 'Tim Penulis',
            'penerbit' => null,
            'tahun_terbit' => 2022,
            'jenis' => JenisBuku::PaketSiswa->value,
            'mata_pelajaran_id' => null,
            'tingkat' => null,
            'keterangan' => null,
            'jumlah_total' => 40,
        ], $ubah);
    }

    public function test_halaman_bertanda_perpustakaan_saja(): void
    {
        $this->assertTrue(is_subclass_of(DaftarBuku::class, TerbukaBagiPetugasPerpustakaan::class));
        $this->assertFalse(is_subclass_of(DaftarBuku::class, TerbukaBagiPetugasPersuratan::class));
    }

    public function test_petugas_perpustakaan_membuka_halaman_dan_melihat_menunya(): void
    {
        $this->actingAs($this->petugas->user);

        $this->assertTrue(DaftarBuku::canAccess());
        $this->assertTrue(DaftarBuku::shouldRegisterNavigation());
        $this->get(DaftarBuku::getUrl(panel: 'guru'))->assertOk();
    }

    public function test_guru_biasa_yang_bukan_petugas_ditolak(): void
    {
        $guruLain = Ptk::factory()->create();
        $this->actingAs($guruLain->user);

        $this->assertFalse(DaftarBuku::canAccess());
        $this->assertFalse(DaftarBuku::shouldRegisterNavigation());
        $this->get(DaftarBuku::getUrl(panel: 'guru'))->assertForbidden();
    }

    public function test_tendik_petugas_persuratan_ditolak_dan_petugas_perpustakaan_tendik_ditolak_di_persuratan(): void
    {
        $petugasPersuratan = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasPersuratan->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->actingAs($petugasPersuratan->user);
        $this->assertFalse(DaftarBuku::canAccess());
        $this->get(DaftarBuku::getUrl(panel: 'guru'))->assertForbidden();

        $tendikPustaka = Ptk::factory()->tendik()->create();
        $this->aturPetugas([(int) $tendikPustaka->getKey()]);

        $this->actingAs($tendikPustaka->user);
        $this->assertTrue(DaftarBuku::canAccess());
        $this->get(DaftarBuku::getUrl(panel: 'guru'))->assertOk();
        $this->get(RegisterSuratKeluar::getUrl(panel: 'guru'))->assertForbidden();
    }

    public function test_daftar_memuat_buku_dengan_stok_tersedia(): void
    {
        $buku = Buku::factory()->paketSiswa()->total(10)->create(['judul' => 'IPA Terpadu']);
        Pinjaman::factory()->count(3)->for($buku)->create();

        $this->halaman()
            ->assertCanSeeTableRecords([$buku])
            ->assertTableColumnStateSet('tersedia', 7, $buku);
    }

    public function test_stok_minus_tampil_sebagai_peringatan_bukan_ditolak(): void
    {
        $buku = Buku::factory()->total(2)->create();
        Pinjaman::factory()->count(3)->for($buku)->create();

        $this->halaman()
            ->assertCanSeeTableRecords([$buku])
            ->assertTableColumnStateSet('tersedia', -1, $buku);
    }

    public function test_aksi_tambah_membuat_buku_lewat_service(): void
    {
        $this->halaman()
            ->callAction('tambah', $this->isian())
            ->assertHasNoFormErrors();

        $buku = Buku::query()->where('judul', 'Matematika Kelas VII')->firstOrFail();
        $this->assertSame(40, $buku->jumlah_total);
        $this->assertSame(JenisBuku::PaketSiswa, $buku->jenis);
    }

    public function test_aksi_tambah_dengan_judul_kosong_menampilkan_galat_service_di_kolom(): void
    {
        $this->halaman()
            ->callAction('tambah', $this->isian(['judul' => '']))
            ->assertHasFormErrors(['judul']);

        $this->assertSame(0, Buku::query()->count());
    }

    public function test_aksi_ubah_tidak_mengubah_jumlah_total(): void
    {
        $buku = Buku::factory()->total(10)->create(['judul' => 'Lama']);

        $this->halaman()
            ->callAction(TestAction::make('ubah')->table($buku), $this->isian(['judul' => 'Baru', 'jumlah_total' => 99]))
            ->assertHasNoFormErrors();

        $buku->refresh();
        $this->assertSame('Baru', $buku->judul);
        $this->assertSame(10, $buku->jumlah_total);
    }

    public function test_aksi_catat_ulang_total_menaikkan_revisi(): void
    {
        $buku = Buku::factory()->total(10)->create();

        $this->halaman()
            ->callAction(TestAction::make('catatUlangTotal')->table($buku), ['jumlah_total' => 25])
            ->assertHasNoFormErrors();

        $buku->refresh();
        $this->assertSame(25, $buku->jumlah_total);
        $this->assertSame(1, $buku->revisi_total);
    }

    public function test_aksi_nonaktifkan_dan_aktifkan(): void
    {
        $buku = Buku::factory()->create();

        $this->halaman()->callAction(TestAction::make('nonaktifkan')->table($buku));
        $this->assertFalse($buku->refresh()->aktif);

        $this->halaman()->callAction(TestAction::make('aktifkan')->table($buku));
        $this->assertTrue($buku->refresh()->aktif);
    }

    public function test_hapus_buku_yang_sudah_dipinjam_ditolak_dengan_pesan_service(): void
    {
        $buku = Buku::factory()->create();
        Pinjaman::factory()->for($buku)->create();

        $this->halaman()->callAction(TestAction::make('hapus')->table($buku));

        $this->assertTrue(Buku::query()->whereKey($buku->getKey())->exists());
    }

    public function test_hapus_buku_yang_belum_dipakai_berhasil(): void
    {
        $buku = Buku::factory()->create();

        $this->halaman()->callAction(TestAction::make('hapus')->table($buku));

        $this->assertFalse(Buku::query()->whereKey($buku->getKey())->exists());
    }
}
