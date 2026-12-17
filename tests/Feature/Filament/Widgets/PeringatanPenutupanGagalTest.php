<?php

namespace Tests\Feature\Filament\Widgets;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KesehatanServer;
use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Filament\Pages\LihatKesehatanServer;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Peringatan di dasbor admin: penutupan presensi gerbang atau jurnal yang
 * gagal dan belum berhasil lagi. Hanya untuk super_admin; pesan galat tidak
 * pernah tampil di dasbor.
 */
class PeringatanPenutupanGagalTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string GERBANG = 'Penutupan presensi gerbang (simas:tutup-presensi) gagal pada 07/12/2026 06.30.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->forgetInstance(CatatanKesehatan::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', (string) config('app.timezone')));
        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_tampil_untuk_super_admin_dengan_label_waktu_dan_tautan_tanpa_pesan_galat(): void
    {
        $this->gagal('gerbang', 'Galat rahasia uji.');
        $this->travel(1)->hours();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSeeText(self::GERBANG)
            ->assertSeeText('Lihat Kesehatan Server.')
            ->assertSee(LihatKesehatanServer::getUrl())
            ->assertDontSeeText('Galat rahasia uji.');
    }

    public function test_tidak_tampil_kalau_penutupan_jenis_yang_sama_berhasil_sesudahnya(): void
    {
        $this->gagal('gerbang', 'Galat uji.');
        $this->travel(15)->minutes();
        app(KesehatanServer::class)->catatPenutupanGerbang();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText('gagal pada');
    }

    public function test_tetap_tampil_kalau_yang_berhasil_sesudahnya_jenis_lain(): void
    {
        $this->gagal('jurnal', 'Galat uji.');
        $this->travel(15)->minutes();
        app(KesehatanServer::class)->catatPenutupanGerbang();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSeeText('Penutupan jurnal (simas:tutup-jurnal) gagal pada 07/12/2026 06.30.');
    }

    public function test_tidak_tampil_tanpa_kegagalan(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText('gagal pada');
    }

    public function test_tidak_tampil_untuk_operator_walau_ada_kegagalan(): void
    {
        $this->gagal('gerbang', 'Galat uji.');

        $this->actingAs(User::factory()->operator()->create())
            ->get('/admin')
            ->assertOk()
            ->assertDontSeeText('gagal pada');
    }

    private function gagal(string $jenis, string $pesan): void
    {
        app(KesehatanServer::class)->catatPenutupanGagal($jenis, new RuntimeException($pesan));
    }
}
