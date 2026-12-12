<?php

namespace Tests\Feature\Filament\Widgets;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Peringatan di dasbor admin: kepala sekolah di Pengaturan Sekolah bukan
 * guru aktif. Tampil hanya untuk operator dan super_admin.
 */
class PeringatanKepalaSekolahTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TEKS = 'Kepala sekolah di Pengaturan Sekolah bukan guru aktif, sehingga tidak bisa membuka panel guru untuk melihat E-POIN. Pilih ulang kepala sekolah di Pengaturan Sekolah.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_the_warning_shows_for_an_operator_when_the_principal_is_not_an_active_teacher(): void
    {
        $this->simpanKepalaSekolahTendik();

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSeeText(self::TEKS);
    }

    public function test_the_warning_shows_for_a_super_admin(): void
    {
        $this->simpanKepalaSekolahTendik();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSeeText(self::TEKS);
    }

    public function test_the_warning_is_hidden_when_the_principal_is_an_active_teacher(): void
    {
        $guru = Ptk::factory()->create();
        app(PengaturanSekolahService::class)->simpan(
            User::factory()->superAdmin()->create(),
            ['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'kepala_sekolah_ptk_id' => $guru->id],
        );

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS);
    }

    public function test_the_warning_is_hidden_when_no_principal_is_set(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS);
    }

    public function test_the_warning_is_hidden_for_a_petugas_presensi(): void
    {
        $this->simpanKepalaSekolahTendik();
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        $this->actingAs($petugas)
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText(self::TEKS);
    }

    /**
     * Kepala sekolah tersimpan sebagai guru lalu berubah menjadi tendik,
     * karena form hanya menerima guru aktif untuk nilai yang baru.
     */
    private function simpanKepalaSekolahTendik(): void
    {
        $ptk = Ptk::factory()->create();
        app(PengaturanSekolahService::class)->simpan(
            User::factory()->superAdmin()->create(),
            ['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'kepala_sekolah_ptk_id' => $ptk->id],
        );
        Ptk::query()->whereKey($ptk->id)->update(['jenis_ptk' => JenisPtk::Tendik->value]);
        app()->forgetInstance(PengaturanSekolah::class);
    }
}
