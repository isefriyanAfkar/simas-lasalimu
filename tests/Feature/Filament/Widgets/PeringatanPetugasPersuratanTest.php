<?php

namespace Tests\Feature\Filament\Widgets;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Peringatan di dasbor admin: belum ada Petugas Persuratan yang aktif.
 * Tampil hanya untuk operator dan super_admin.
 */
class PeringatanPetugasPersuratanTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TEKS = 'Belum ada Petugas Persuratan yang aktif, sehingga surat keluar belum bisa disusun dan surat masuk belum bisa dicatat. Pilih petugas di Pengaturan Sekolah.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_peringatan_tampil_bagi_operator_dan_super_admin_bila_belum_ada_petugas(): void
    {
        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get('/admin')->assertOk()->assertSeeText(self::TEKS);
        }
    }

    public function test_peringatan_hilang_bila_ada_petugas_aktif_guru_atau_tendik(): void
    {
        $this->aturPetugas(Ptk::factory()->tendik()->create());

        $this->actingAs(User::factory()->operator()->create())->get('/admin')->assertOk()->assertDontSeeText(self::TEKS);
    }

    public function test_peringatan_tampil_lagi_bila_satu_satunya_petugas_sudah_tidak_aktif(): void
    {
        $tendik = Ptk::factory()->tendik()->create();
        $this->aturPetugas($tendik);
        $tendik->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        $this->actingAs(User::factory()->operator()->create())->get('/admin')->assertOk()->assertSeeText(self::TEKS);
    }

    public function test_peringatan_tampil_bila_satu_satunya_petugas_akunnya_nonaktif(): void
    {
        $tendik = Ptk::factory()->tendik()->create();
        $this->aturPetugas($tendik);
        $tendik->user->update(['status_aktif' => false]);

        $this->actingAs(User::factory()->operator()->create())->get('/admin')->assertOk()->assertSeeText(self::TEKS);
    }

    public function test_peringatan_tidak_tampil_bagi_petugas_presensi(): void
    {
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        $this->actingAs($petugas)->get('/admin')->assertOk()->assertDontSeeText(self::TEKS);
    }

    private function aturPetugas(Ptk $ptk): void
    {
        app(PengaturanSekolahService::class)->simpan(User::factory()->superAdmin()->create(), [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'petugas_persuratan_ptk_ids' => [(int) $ptk->getKey()],
        ]);
    }
}
