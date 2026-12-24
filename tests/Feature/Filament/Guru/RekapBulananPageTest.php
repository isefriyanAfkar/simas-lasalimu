<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Kunjungan;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Filament\Guru\Pages\Perpustakaan\DaftarBuku;
use App\Filament\Guru\Pages\Perpustakaan\Denda;
use App\Filament\Guru\Pages\Perpustakaan\Pinjam;
use App\Filament\Guru\Pages\Perpustakaan\RekapBulanan;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Rekap Perpustakaan di panel guru (/guru/rekap-perpustakaan): terbuka bagi
 * Petugas Perpustakaan (guru dan tendik) dan kepala sekolah yang menjabat;
 * kepala sekolah yang bukan petugas hanya membuka halaman ini. Angkanya
 * diuji di RekapPerpustakaanTest. Hari ini dibekukan pada 21 Desember 2026.
 */
class RekapBulananPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $petugas;

    private Ptk $kepala;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $this->travelTo('2026-12-21 08:00:00');
        Filament::setCurrentPanel('guru');

        $this->petugas = Ptk::factory()->create();
        $this->kepala = Ptk::factory()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $this->petugas->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $this->kepala->getKey();
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);
    }

    public function test_halaman_bertanda_perpustakaan_saja(): void
    {
        $this->assertTrue(is_subclass_of(RekapBulanan::class, TerbukaBagiPetugasPerpustakaan::class));
        $this->assertFalse(is_subclass_of(RekapBulanan::class, TerbukaBagiPetugasPersuratan::class));
    }

    public function test_petugas_guru_petugas_tendik_dan_kepala_sekolah_membuka_halaman_dan_melihat_menunya(): void
    {
        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $this->petugas->getKey(), (int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        foreach ([$this->petugas->user, $tendik->user, $this->kepala->user] as $akun) {
            $this->actingAs($akun)->get(RekapBulanan::getUrl(panel: 'guru'))->assertOk()->assertSeeText('Rekap Perpustakaan');
            $this->assertTrue(RekapBulanan::canAccess());
            $this->assertTrue(RekapBulanan::shouldRegisterNavigation());
        }
    }

    public function test_kepala_sekolah_yang_bukan_petugas_hanya_membuka_halaman_rekap(): void
    {
        $this->actingAs($this->kepala->user);

        foreach ([Denda::class, DaftarBuku::class, Pinjam::class] as $halaman) {
            $this->assertFalse($halaman::canAccess(), $halaman);
            $this->assertFalse($halaman::shouldRegisterNavigation(), $halaman);
            $this->get($halaman::getUrl(panel: 'guru'))->assertForbidden();
        }

        $this->get(RekapBulanan::getUrl(panel: 'guru'))->assertOk();
    }

    public function test_guru_biasa_tendik_biasa_petugas_persuratan_siswa_dan_operator_ditolak(): void
    {
        $petugasSurat = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);
        $operator = User::factory()->operator()->create();

        foreach ([Ptk::factory()->create()->user, Ptk::factory()->tendik()->create()->user, $petugasSurat->user, Siswa::factory()->create()->user, $operator] as $akun) {
            $this->actingAs($akun)->get(RekapBulanan::getUrl(panel: 'guru'))->assertForbidden();
            $this->assertFalse(RekapBulanan::canAccess());
            $this->assertFalse(RekapBulanan::shouldRegisterNavigation());
            Livewire::test(RekapBulanan::class)->assertForbidden();
        }
    }

    public function test_kepala_sekolah_yang_diganti_kehilangan_akses(): void
    {
        $baru = Ptk::factory()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $baru->getKey();
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->actingAs($this->kepala->user)->get(RekapBulanan::getUrl(panel: 'guru'))->assertForbidden();
        $this->actingAs($baru->user)->get(RekapBulanan::getUrl(panel: 'guru'))->assertOk();
    }

    public function test_bawaan_bulan_berjalan_dan_pilihan_bulan_menampilkan_angkanya_tanpa_nama_siswa(): void
    {
        $rombel = Rombel::factory()->create();
        $siswa = Siswa::factory()->create();
        $siswa->user->update(['name' => 'Nama Siswa Rahasia']);
        $buku = Buku::factory()->create(['judul' => 'Buku Uji Rekap']);
        Pinjaman::factory()->create([
            'buku_id' => $buku->getKey(),
            'siswa_id' => $siswa->getKey(),
            'rombel_id' => $rombel->getKey(),
            'tahun_ajaran_id' => $rombel->tahun_ajaran_id,
            'tanggal_pinjam' => '2026-12-10',
            'jatuh_tempo' => '2026-12-17',
        ]);
        $this->actingAs($this->petugas->user);

        Livewire::test(RekapBulanan::class)
            ->assertSet('bulan', '2026-12')
            ->assertSeeText('Desember 2026')
            ->assertSeeText('Buku Uji Rekap')
            ->assertDontSeeText('Nama Siswa Rahasia')
            ->assertDontSeeText('Tersedia')
            ->set('bulan', '2026-11')
            ->assertSeeText('Belum ada pinjaman pada bulan ini.')
            ->assertDontSeeText('Buku Uji Rekap')
            ->assertDontSeeText('Tersedia')
            ->assertDontSeeText('bukan akhir bulan');
    }

    public function test_layar_menampilkan_jumlah_kunjungan_dan_belum_dicatat_untuk_bulan_sebelumnya(): void
    {
        $rombel = Rombel::factory()->create();
        $siswa = Siswa::factory()->create();
        Kunjungan::factory()->create(['siswa_id' => $siswa->getKey(), 'rombel_id' => $rombel->getKey(), 'tanggal' => '2026-12-10', 'waktu' => '2026-12-10 08:00:00']);
        Kunjungan::factory()->create(['siswa_id' => $siswa->getKey(), 'rombel_id' => $rombel->getKey(), 'tanggal' => '2026-12-11', 'waktu' => '2026-12-11 08:00:00']);
        $this->actingAs($this->petugas->user);

        Livewire::test(RekapBulanan::class)
            ->assertSeeText('Kunjungan perpustakaan')
            ->assertSeeTextInOrder(['Jumlah kunjungan', '2', 'Orang berbeda', '1'])
            ->assertDontSeeText('Belum dicatat')
            ->set('bulan', '2026-11')
            ->assertSeeTextInOrder(['Jumlah kunjungan', 'Belum dicatat', 'Orang berbeda', 'Belum dicatat']);
    }

    public function test_bulan_tidak_sah_dari_klien_jatuh_ke_bulan_berjalan(): void
    {
        $this->actingAs($this->petugas->user);

        Livewire::test(RekapBulanan::class)
            ->set('bulan', '2030-05')
            ->assertSeeText('Desember 2026');
    }
}
