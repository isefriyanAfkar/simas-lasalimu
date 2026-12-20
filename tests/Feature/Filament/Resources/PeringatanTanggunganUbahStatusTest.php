<?php

namespace Tests\Feature\Filament\Resources;

use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Filament\Resources\Ptks\Pages\ListPtks;
use App\Filament\Resources\Siswas\Pages\ListSiswas;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Modal Ubah status siswa dan PTK menampilkan tanggungan perpustakaan
 * (kontrak TanggunganSebelumKeluar) sebagai peringatan. Hanya peringatan:
 * ubah status tetap berhasil dan pinjaman tidak berubah.
 */
class PeringatanTanggunganUbahStatusTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());
    }

    private function deskripsiModal(Testable $halaman): string
    {
        return (string) $halaman->instance()->getMountedAction()?->getModalDescription();
    }

    public function test_modal_siswa_menampilkan_tanggungan_perpustakaan(): void
    {
        $siswa = Siswa::factory()->create();
        Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Matematika X']), 'buku')->create(['jatuh_tempo' => '2027-01-03']);

        $halaman = Livewire::test(ListSiswas::class)->mountAction(TestAction::make('ubahStatus')->table($siswa));

        $deskripsi = $this->deskripsiModal($halaman);
        $this->assertStringContainsString('Akun siswa ikut dinonaktifkan.', $deskripsi);
        $this->assertStringContainsString('Perhatian: 1 buku belum dikembalikan: Matematika X (jatuh tempo 3 Januari 2027).', $deskripsi);
        $this->assertStringContainsString('Pinjaman tidak ikut berubah', $deskripsi);
    }

    public function test_modal_siswa_tanpa_tanggungan_tidak_menampilkan_peringatan(): void
    {
        $siswa = Siswa::factory()->create();

        $halaman = Livewire::test(ListSiswas::class)->mountAction(TestAction::make('ubahStatus')->table($siswa));

        $deskripsi = $this->deskripsiModal($halaman);
        $this->assertStringContainsString('Akun siswa ikut dinonaktifkan.', $deskripsi);
        $this->assertStringNotContainsString('Perhatian', $deskripsi);
    }

    public function test_ubah_status_siswa_tetap_berhasil_walau_ada_tanggungan(): void
    {
        $siswa = Siswa::factory()->create();
        $pinjaman = Pinjaman::factory()->for($siswa)->create();

        Livewire::test(ListSiswas::class)
            ->callAction(TestAction::make('ubahStatus')->table($siswa), data: [
                'status' => 'lulus',
                'tanggal_keluar' => '2026-12-21',
                'keterangan_keluar' => 'Lulus',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame(StatusSiswa::Lulus, $siswa->fresh()->status);
        $this->assertSame(StatusPinjaman::Dipinjam, $pinjaman->fresh()->status);
    }

    public function test_modal_ptk_menampilkan_tanggungan_perpustakaan(): void
    {
        $ptk = Ptk::factory()->create();
        Pinjaman::factory()->untukPtk()->for(Buku::factory()->state(['judul' => 'Panduan Guru']), 'buku')->create(['ptk_id' => $ptk->getKey(), 'jatuh_tempo' => '2027-06-26']);

        $halaman = Livewire::test(ListPtks::class)->mountAction(TestAction::make('ubahStatus')->table($ptk));

        $deskripsi = $this->deskripsiModal($halaman);
        $this->assertStringContainsString('Akun pengguna ikut dinonaktifkan', $deskripsi);
        $this->assertStringContainsString('Perhatian: 1 buku belum dikembalikan: Panduan Guru (jatuh tempo 26 Juni 2027).', $deskripsi);
        $this->assertStringContainsString('Pinjaman tidak ikut berubah', $deskripsi);
    }

    public function test_modal_ptk_tanpa_tanggungan_tidak_menampilkan_peringatan(): void
    {
        $ptk = Ptk::factory()->create();

        $halaman = Livewire::test(ListPtks::class)->mountAction(TestAction::make('ubahStatus')->table($ptk));

        $deskripsi = $this->deskripsiModal($halaman);
        $this->assertStringContainsString('Akun pengguna ikut dinonaktifkan', $deskripsi);
        $this->assertStringNotContainsString('Perhatian', $deskripsi);
    }
}
