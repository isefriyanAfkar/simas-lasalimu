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
 * gagal per menit), ditambah rem longgar per IP (60 percobaan gagal atau
 * ditolak per menit; masuk berhasil tidak dihitung), supaya guru yang berbagi
 * satu IP WiFi sekolah tidak saling mengunci. IPv6 dihitung per blok /64 dan
 * IPv4-mapped sama dengan IPv4-nya.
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

    public function test_batas_per_ip_hanya_berlaku_untuk_ip_itu(): void
    {
        foreach (range(1, 60) as $nomor) {
            $this->gagalkan("tidak.ada.{$nomor}", '10.0.0.1', 1);
        }

        $this->assertRejected(fn () => app(PembatasPercobaanMasuk::class)->periksa('tidak.ada.61', '10.0.0.1'));

        app(PembatasPercobaanMasuk::class)->periksa('tidak.ada.61', '10.0.0.2');
        $this->addToAssertionCount(1);
    }

    public function test_tujuh_puluh_masuk_berhasil_dari_satu_ip_dalam_satu_menit_semuanya_lolos(): void
    {
        foreach (range(1, 70) as $nomor) {
            User::factory()->operator()->create(['username' => "guru{$nomor}"]);
        }

        foreach (range(1, 70) as $nomor) {
            Auth::guard()->logout();

            $this->coba("guru{$nomor}", 'password')
                ->assertHasNoErrors()
                ->assertRedirect(Filament::getUrl());
        }
    }

    public function test_masuk_berhasil_tidak_dihitung_dan_tidak_mengosongkan_rem_ip(): void
    {
        $pembatas = app(PembatasPercobaanMasuk::class);

        foreach (range(1, 59) as $nomor) {
            $this->gagalkan("tidak.ada.{$nomor}", '10.0.0.1', 1);
        }

        $pembatas->periksa('budi', '10.0.0.1');
        $pembatas->catatBerhasil('budi', '10.0.0.1');

        $this->gagalkan('tidak.ada.60', '10.0.0.1', 1);

        $this->assertRejected(fn () => $pembatas->periksa('tidak.ada.61', '10.0.0.1'));
    }

    public function test_penolakan_karena_nama_terkunci_dihitung_ke_rem_ip(): void
    {
        $pembatas = app(PembatasPercobaanMasuk::class);

        $this->gagalkan('budi', '10.0.0.1', 5);

        foreach (range(1, 55) as $ke) {
            $this->assertRejected(fn () => $pembatas->periksa('budi', '10.0.0.1'));
        }

        $this->assertRejected(fn () => $pembatas->periksa('guru.lain', '10.0.0.1'));
    }

    public function test_alamat_ipv6_dalam_satu_blok_64_berbagi_jatah_gagal(): void
    {
        $this->gagalkan('budi', '2001:db8:1:2::1', 5);

        $this->assertRejected(fn () => app(PembatasPercobaanMasuk::class)->periksa('budi', '2001:db8:1:2:ffff:1:2:3'));
    }

    public function test_alamat_ipv6_di_blok_64_lain_tidak_ikut_terkunci(): void
    {
        $this->gagalkan('budi', '2001:db8:1:2::1', 5);

        app(PembatasPercobaanMasuk::class)->periksa('budi', '2001:db8:1:3::1');
        $this->addToAssertionCount(1);
    }

    public function test_bentuk_tulisan_berbeda_dari_alamat_ipv6_yang_sama_berbagi_jatah_gagal(): void
    {
        $this->gagalkan('budi', '2001:DB8:0:0:0:0:0:1', 5);

        $this->assertRejected(fn () => app(PembatasPercobaanMasuk::class)->periksa('budi', '2001:db8::1'));
    }

    public function test_alamat_ipv4_tidak_dipotong_ke_blok(): void
    {
        $this->gagalkan('budi', '192.168.10.1', 5);

        $this->assertRejected(fn () => app(PembatasPercobaanMasuk::class)->periksa('budi', '192.168.10.1'));

        app(PembatasPercobaanMasuk::class)->periksa('budi', '192.168.10.2');
        $this->addToAssertionCount(1);
    }

    public function test_alamat_ipv4_mapped_berbagi_jatah_dengan_alamat_ipv4_nya(): void
    {
        $this->gagalkan('budi', '::ffff:10.0.0.1', 5);

        $this->assertRejected(fn () => app(PembatasPercobaanMasuk::class)->periksa('budi', '10.0.0.1'));
    }

    public function test_rem_per_ip_dihitung_bersama_untuk_satu_blok_ipv6_64(): void
    {
        foreach (range(1, 60) as $nomor) {
            $this->gagalkan("tidak.ada.{$nomor}", '2001:db8:1:2::'.dechex($nomor), 1);
        }

        $this->assertRejected(fn () => app(PembatasPercobaanMasuk::class)->periksa('tidak.ada.61', '2001:db8:1:2::abcd'));

        app(PembatasPercobaanMasuk::class)->periksa('tidak.ada.61', '2001:db8:1:3::1');
        $this->addToAssertionCount(1);
    }

    public function test_sisa_detik_dan_nama_terkunci_dikirim_ke_halaman_saat_ditolak_batas_nama(): void
    {
        User::factory()->operator()->create(['username' => 'budi']);

        foreach (range(1, 5) as $ke) {
            $this->coba('budi', 'salah')
                ->assertSet('sisaDetikTerkunci', null)
                ->assertSet('namaPenggunaTerkunci', null);
        }

        $ditolak = $this->coba(' BUDI ', 'salah');

        $this->assertSisaDetikSamaDenganPesan($ditolak);
        $ditolak->assertSet('namaPenggunaTerkunci', 'budi');
    }

    public function test_sisa_detik_dan_nama_terkunci_dikirim_ke_halaman_saat_ditolak_batas_ip(): void
    {
        foreach (range(1, 60) as $nomor) {
            $this->gagalkan("tidak.ada.{$nomor}", '127.0.0.1', 1);
        }

        $ditolak = $this->coba('Guru.Baru', 'salah');

        $this->assertSisaDetikSamaDenganPesan($ditolak);
        $ditolak->assertSet('namaPenggunaTerkunci', 'guru.baru');
    }

    public function test_sisa_detik_dan_nama_terkunci_dikosongkan_saat_percobaan_berikutnya_tidak_ditolak(): void
    {
        User::factory()->operator()->create(['username' => 'budi']);
        User::factory()->operator()->create(['username' => 'guru.b']);

        foreach (range(1, 5) as $ke) {
            $this->coba('budi', 'salah');
        }

        $halaman = $this->coba('budi', 'salah');
        $this->assertSisaDetikSamaDenganPesan($halaman);

        $halaman->fillForm(['username' => 'guru.b', 'password' => 'salah'])
            ->call('authenticate')
            ->assertHasErrors(['data.username' => __('filament-panels::auth/pages/login.messages.failed')])
            ->assertSet('sisaDetikTerkunci', null)
            ->assertSet('namaPenggunaTerkunci', null);

        $this->coba('budi', 'salah')->assertSet('namaPenggunaTerkunci', 'budi')
            ->fillForm(['username' => 'guru.b', 'password' => 'password'])
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertSet('sisaDetikTerkunci', null)
            ->assertSet('namaPenggunaTerkunci', null);
    }

    public function test_halaman_memuat_sisa_detik_dan_nama_terkunci_untuk_hitung_mundur(): void
    {
        User::factory()->operator()->create(['username' => 'budi']);

        $this->coba('budi', 'salah')
            ->assertSeeHtml('x-data="hitungMundurMasuk($el.dataset)"')
            ->assertSeeHtml('data-sisa-detik=""')
            ->assertSeeHtml('data-nama-pengguna=""');

        foreach (range(1, 4) as $ke) {
            $this->coba('budi', 'salah');
        }

        $ditolak = $this->coba('budi', 'salah');
        $sisaDetik = $ditolak->get('sisaDetikTerkunci');

        $ditolak->assertSeeHtml("data-sisa-detik=\"{$sisaDetik}\"")
            ->assertSeeHtml('data-nama-pengguna="budi"');
    }

    /**
     * Sisa detik yang dikirim ke halaman sama dengan angka di pesan
     * penolakan, antara 1 dan 60.
     */
    private function assertSisaDetikSamaDenganPesan(Testable $halaman): void
    {
        $sisaDetik = $halaman->get('sisaDetikTerkunci');

        $this->assertIsInt($sisaDetik);
        $this->assertGreaterThanOrEqual(1, $sisaDetik);
        $this->assertLessThanOrEqual(60, $sisaDetik);
        $this->assertSame(
            "Terlalu banyak percobaan masuk. Coba lagi dalam {$sisaDetik} detik.",
            $halaman->errors()->first('data.username'),
        );
    }

    /**
     * Menjalankan alur pemanggil untuk percobaan gagal: periksa, lalu
     * catatGagal, sebanyak $kali.
     */
    private function gagalkan(string $username, string $ip, int $kali): void
    {
        $pembatas = app(PembatasPercobaanMasuk::class);

        foreach (range(1, $kali) as $ke) {
            $pembatas->periksa($username, $ip);
            $pembatas->catatGagal($username, $ip);
        }
    }

    private function coba(string $username, string $password): Testable
    {
        return Livewire::test(Login::class)
            ->fillForm(['username' => $username, 'password' => $password])
            ->call('authenticate');
    }
}
