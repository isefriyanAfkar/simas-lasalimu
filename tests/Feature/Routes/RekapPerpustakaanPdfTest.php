<?php

namespace Tests\Feature\Routes;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Guru\Pages\Perpustakaan\RekapBulanan;
use App\Filament\Pages\LihatRekapPerpustakaan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Rute perpustakaan.rekap.pdf: PDF rekap bulanan hanya untuk yang berhak
 * melihat rekap (petugas, kepala sekolah, operator, super admin), diperiksa
 * lagi di server. Tombol unduh ada di halaman /guru dan /admin. Hari ini
 * dibekukan pada 21 Desember 2026.
 */
class RekapPerpustakaanPdfTest extends TestCase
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

        $this->petugas = Ptk::factory()->create();
        $this->kepala = Ptk::factory()->create();
        $perpustakaan = app(PengaturanPerpustakaan::class);
        $perpustakaan->petugas_ptk_ids = [(int) $this->petugas->getKey()];
        $perpustakaan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $this->kepala->getKey();
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);
    }

    public function test_petugas_kepala_sekolah_operator_dan_super_admin_mendapat_pdf_satu_halaman(): void
    {
        $akunBerhak = [
            'petugas' => $this->petugas->user,
            'kepala sekolah' => $this->kepala->user,
            'operator' => User::factory()->operator()->create(),
            'super admin' => User::factory()->superAdmin()->create(),
        ];

        foreach ($akunBerhak as $nama => $akun) {
            $respons = $this->actingAs($akun)->get(route('perpustakaan.rekap.pdf', '2026-11'));

            $respons->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', (string) $respons->getContent(), $nama);
            $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b(?!s)/', (string) $respons->getContent()), $nama);
            $this->assertStringContainsString('rekap-perpustakaan-2026-11.pdf', (string) $respons->headers->get('Content-Disposition'), $nama);
            $this->assertStringContainsString('no-store', (string) $respons->headers->get('Cache-Control'), $nama);
        }
    }

    public function test_bulan_berjalan_dapat_dicetak(): void
    {
        $this->actingAs($this->petugas->user)
            ->get(route('perpustakaan.rekap.pdf', '2026-12'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_guru_biasa_tendik_petugas_persuratan_siswa_dan_akun_tanpa_peran_ditolak(): void
    {
        $petugasSurat = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $akunDitolak = [
            'guru biasa' => Ptk::factory()->create()->user,
            'tendik bukan petugas' => Ptk::factory()->tendik()->create()->user,
            'petugas persuratan' => $petugasSurat->user,
            'siswa' => Siswa::factory()->create()->user,
            'akun tanpa peran' => User::factory()->create(),
        ];

        foreach ($akunDitolak as $akun) {
            $this->actingAs($akun)->get(route('perpustakaan.rekap.pdf', '2026-11'))->assertForbidden();
        }
    }

    public function test_petugas_nonaktif_dan_kepala_sekolah_yang_sudah_diganti_ditolak(): void
    {
        $this->petugas->user->update(['status_aktif' => false]);
        $this->actingAs($this->petugas->user->refresh())->get(route('perpustakaan.rekap.pdf', '2026-11'))->assertForbidden();

        $baru = Ptk::factory()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $baru->getKey();
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->actingAs($this->kepala->user)->get(route('perpustakaan.rekap.pdf', '2026-11'))->assertForbidden();
    }

    public function test_tamu_diarahkan_masuk(): void
    {
        $this->get(route('perpustakaan.rekap.pdf', '2026-11'))->assertRedirect();
    }

    public function test_bulan_masa_depan_dan_bulan_tidak_sah_ditolak_dan_format_salah_tidak_ada(): void
    {
        $this->actingAs($this->petugas->user);

        $this->get(route('perpustakaan.rekap.pdf', '2027-01'))->assertStatus(422);
        $this->get(route('perpustakaan.rekap.pdf', '2026-13'))->assertStatus(422);
        $this->get(route('perpustakaan.rekap.pdf', '2026-00'))->assertStatus(422);
        $this->get('/perpustakaan/rekap/bulan-ini/pdf')->assertNotFound();
    }

    public function test_halaman_guru_dan_admin_punya_tombol_unduh_ke_bulan_terpilih(): void
    {
        Filament::setCurrentPanel('guru');
        $this->actingAs($this->petugas->user);

        Livewire::test(RekapBulanan::class)
            ->assertActionExists('unduhPdf')
            ->assertActionHasUrl('unduhPdf', route('perpustakaan.rekap.pdf', '2026-12'))
            ->set('bulan', '2026-11')
            ->assertActionHasUrl('unduhPdf', route('perpustakaan.rekap.pdf', '2026-11'));

        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(LihatRekapPerpustakaan::class)
            ->assertActionExists('unduhPdf')
            ->assertActionHasUrl('unduhPdf', route('perpustakaan.rekap.pdf', '2026-12'));
    }
}
