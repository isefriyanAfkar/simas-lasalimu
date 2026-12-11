<?php

namespace Tests\Feature\Auth;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PembatasPercobaanMasuk;
use App\Filament\Pages\Auth\Login;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Pembatasan percobaan masuk: kuncinya nama pengguna ditambah IP (5 percobaan
 * gagal per menit), ditambah rem longgar per IP (60 percobaan per menit), supaya
 * guru yang berbagi satu IP WiFi sekolah tidak saling mengunci.
 */
class PembatasMasukTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string POLA_PESAN_DITOLAK = '/^Terlalu banyak percobaan masuk\. Coba lagi dalam \d+ detik\.$/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_sepuluh_guru_berbeda_dari_satu_ip_berhasil_masuk_dalam_satu_menit(): void
    {
        foreach (range(1, 10) as $nomor) {
            User::factory()->operator()->create(['username' => "guru{$nomor}"]);
        }

        foreach (range(1, 10) as $nomor) {
            Auth::guard()->logout();

            $this->coba("guru{$nomor}", 'password')
                ->assertHasNoErrors()
                ->assertRedirect(Filament::getUrl());
        }
    }

    public function test_percobaan_berhasil_tidak_menghabiskan_jatah_nama_pengguna(): void
    {
        User::factory()->operator()->create(['username' => 'budi']);

        foreach (range(1, 8) as $ke) {
            Auth::guard()->logout();

            $this->coba('budi', 'password')
                ->assertHasNoErrors()
                ->assertRedirect(Filament::getUrl());
        }
    }

    public function test_percobaan_gagal_keenam_untuk_satu_nama_pengguna_ditolak_dengan_pesan_detik(): void
    {
        User::factory()->operator()->create(['username' => 'budi']);

        foreach (range(1, 5) as $ke) {
            $this->coba('budi', 'salah')
                ->assertHasErrors(['data.username' => __('filament-panels::auth/pages/login.messages.failed')]);
        }

        $keenam = $this->coba('budi', 'salah')->assertHasErrors('data.username');

        $this->assertMatchesRegularExpression(self::POLA_PESAN_DITOLAK, $keenam->errors()->first('data.username'));
        $this->assertGuest();
    }

    public function test_nama_pengguna_yang_terkunci_ditolak_walau_kata_sandinya_benar(): void
    {
        User::factory()->operator()->create(['username' => 'budi']);

        foreach (range(1, 5) as $ke) {
            $this->coba('budi', 'salah');
        }

        $benar = $this->coba('budi', 'password')->assertHasErrors('data.username');

        $this->assertMatchesRegularExpression(self::POLA_PESAN_DITOLAK, $benar->errors()->first('data.username'));
        $this->assertGuest();
    }

    public function test_lima_kali_salah_untuk_guru_a_tidak_menghalangi_guru_b_dari_ip_yang_sama(): void
    {
        User::factory()->operator()->create(['username' => 'guru.a']);
        User::factory()->operator()->create(['username' => 'guru.b']);

        foreach (range(1, 6) as $ke) {
            $this->coba('guru.a', 'salah');
        }

        $this->coba('guru.b', 'password')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());
    }

    public function test_nama_pengguna_yang_sama_dari_ip_lain_tidak_ikut_terkunci(): void
    {
        $pembatas = app(PembatasPercobaanMasuk::class);

        foreach (range(1, 5) as $ke) {
            $pembatas->periksa('budi', '10.0.0.1');
            $pembatas->catatGagal('budi', '10.0.0.1');
        }

        $this->assertRejected(fn () => $pembatas->periksa('budi', '10.0.0.1'));

        $pembatas->periksa('budi', '10.0.0.2');
        $this->addToAssertionCount(1);
    }

    /**
     * @param  callable(): void  $percobaan
     */
    private function assertRejected(callable $percobaan): void
    {
        try {
            $percobaan();
        } catch (ValidationException $galat) {
            $this->assertMatchesRegularExpression(self::POLA_PESAN_DITOLAK, $galat->errors()['data.username'][0]);

            return;
        }

        $this->fail('Percobaan seharusnya ditolak.');
    }

    public function test_huruf_besar_dan_spasi_pada_nama_pengguna_memakai_jatah_yang_sama(): void
    {
        User::factory()->operator()->create(['username' => 'budi']);

        foreach (['budi', 'BUDI', ' Budi ', 'budi', 'BuDi'] as $nama) {
            $this->coba($nama, 'salah');
        }

        $this->assertMatchesRegularExpression(
            self::POLA_PESAN_DITOLAK,
            $this->coba(' budi', 'salah')->errors()->first('data.username'),
        );
    }

    public function test_berhasil_masuk_mengosongkan_hitungan_gagal_nama_pengguna_itu(): void
    {
        User::factory()->operator()->create(['username' => 'budi']);

        foreach (range(1, 4) as $ke) {
            $this->coba('budi', 'salah');
        }

        $this->coba('budi', 'password')->assertHasNoErrors();
        Auth::guard()->logout();

        foreach (range(1, 5) as $ke) {
            $this->coba('budi', 'salah')
                ->assertHasErrors(['data.username' => __('filament-panels::auth/pages/login.messages.failed')]);
        }
    }

    public function test_batas_per_ip_menolak_percobaan_keenam_puluh_satu_walau_nama_pengguna_berbeda(): void
    {
        foreach (range(1, 60) as $nomor) {
            $this->coba("tidak.ada.{$nomor}", 'salah')
                ->assertHasErrors(['data.username' => __('filament-panels::auth/pages/login.messages.failed')]);
        }

        $keenamPuluhSatu = $this->coba('tidak.ada.61', 'salah')->assertHasErrors('data.username');

        $this->assertMatchesRegularExpression(self::POLA_PESAN_DITOLAK, $keenamPuluhSatu->errors()->first('data.username'));
    }

    public function test_batas_per_ip_menghitung_percobaan_berhasil_juga_dan_hanya_untuk_ip_itu(): void
    {
        $pembatas = app(PembatasPercobaanMasuk::class);

        foreach (range(1, 60) as $ke) {
            $pembatas->periksa('budi', '10.0.0.1');
            $pembatas->catatBerhasil('budi', '10.0.0.1');
        }

        $this->assertRejected(fn () => $pembatas->periksa('budi', '10.0.0.1'));

        $pembatas->periksa('budi', '10.0.0.2');
        $this->addToAssertionCount(1);
    }

    private function coba(string $username, string $password): Testable
    {
        return Livewire::test(Login::class)
            ->fillForm(['username' => $username, 'password' => $password])
            ->call('authenticate');
    }
}
