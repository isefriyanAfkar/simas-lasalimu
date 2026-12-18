<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KesehatanServer;
use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Filament\Pages\LihatKesehatanServer;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Halaman Kesehatan Server di panel admin: hanya super_admin, di grup
 * Pengaturan, menampilkan nilai PHP web dengan tanda cukup atau kurang,
 * tanpa isi .env, kunci, atau path server.
 */
class KesehatanServerPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_super_admin_melihat_setiap_baris_dengan_tanda_dan_alasannya(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(LihatKesehatanServer::getUrl())
            ->assertOk()
            ->assertSeeText('Kesehatan Server')
            ->assertSeeText('Versi PHP')
            ->assertSeeText(PHP_VERSION)
            ->assertSeeText('upload_max_filesize')
            ->assertSeeText('Penjadwal (schedule:run)')
            ->assertSeeText('belum pernah tercatat')
            ->assertSeeText('Kurang')
            ->assertSeeText('Cron menjalankan schedule:run setiap menit. Lebih dari 5 menit tanpa catatan berarti cron tidak berjalan.')
            ->assertSeeText('Nilai dibaca dari PHP yang melayani halaman web ini, bukan dari PHP baris perintah.');
    }

    public function test_menampilkan_ip_terdeteksi_dan_keberadaan_header_x_forwarded_for_tanpa_nilainya(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeader('X-Forwarded-For', '203.0.113.9')
            ->get(LihatKesehatanServer::getUrl())
            ->assertOk()
            ->assertSeeText('IP terdeteksi untuk permintaan ini')
            ->assertSeeText('198.51.100.7')
            ->assertSeeText('Header X-Forwarded-For')
            ->assertDontSee('203.0.113.9');
    }

    public function test_menampilkan_tidak_ada_kalau_header_x_forwarded_for_tidak_dikirim(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(LihatKesehatanServer::getUrl())
            ->assertOk()
            ->assertSeeText('Header X-Forwarded-For')
            ->assertSeeText('tidak ada');
    }

    public function test_tidak_menampilkan_path_server_kunci_atau_isi_env(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(LihatKesehatanServer::getUrl())
            ->assertOk()
            ->assertDontSee(base_path())
            ->assertDontSee(str_replace('\\', '/', base_path()))
            ->assertDontSee((string) config('app.key'))
            ->assertDontSee('APP_KEY')
            ->assertDontSee('DB_PASSWORD');
    }

    public function test_baris_penutupan_gagal_terakhir_tidak_ada_saat_tertutup_dan_memuat_label_dan_pesan_saat_terbuka(): void
    {
        $this->app->forgetInstance(CatatanKesehatan::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', (string) config('app.timezone')));
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->get(LihatKesehatanServer::getUrl())
            ->assertOk()
            ->assertSeeText('Penutupan gagal terakhir')
            ->assertSeeText('tidak ada')
            ->assertDontSeeText('Ada penutupan yang gagal dan belum berhasil lagi.');

        app(KesehatanServer::class)->catatPenutupanGagal('jurnal', new RuntimeException('Galat uji.'));

        $this->actingAs($admin)
            ->get(LihatKesehatanServer::getUrl())
            ->assertOk()
            ->assertSeeText('Penutupan jurnal (simas:tutup-jurnal), 07/12/2026 06.30: RuntimeException: Galat uji.')
            ->assertSeeText('Perlu dicek')
            ->assertSeeText('Ada penutupan yang gagal dan belum berhasil lagi. Lihat log aplikasi untuk rincian; penutupan dicoba lagi otomatis di jalan berikutnya.');
    }

    public function test_menampilkan_alamat_qr_verifikasi_dengan_peringatan_bila_bukan_https_atau_lokal(): void
    {
        $admin = User::factory()->superAdmin()->create();

        foreach (['http://domain.sch.id', 'http://localhost', 'https://127.0.0.1'] as $alamat) {
            config(['app.url' => $alamat]);

            $this->actingAs($admin)
                ->get(LihatKesehatanServer::getUrl())
                ->assertOk()
                ->assertSeeText('Alamat QR verifikasi dokumen')
                ->assertSeeText($alamat)
                ->assertSeeText('Kurang');
        }
    }

    public function test_alamat_qr_verifikasi_https_sungguhan_tanpa_peringatan_alamat(): void
    {
        config(['app.url' => 'https://domain.sch.id']);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(LihatKesehatanServer::getUrl())
            ->assertOk()
            ->assertSeeText('Alamat QR verifikasi dokumen')
            ->assertSeeText('https://domain.sch.id')
            ->assertDontSeeText('tidak memakai https')
            ->assertDontSeeText('mengarah ke komputer lokal');
    }

    public function test_ada_di_grup_pengaturan(): void
    {
        $this->assertSame('Pengaturan', LihatKesehatanServer::getNavigationGroup());
    }

    public function test_operator_mendapat_403(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get(LihatKesehatanServer::getUrl())
            ->assertForbidden();

        Livewire::test(LihatKesehatanServer::class)->assertForbidden();
    }
}
