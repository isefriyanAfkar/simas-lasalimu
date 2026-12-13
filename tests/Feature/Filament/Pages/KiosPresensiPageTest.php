<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\ScanPresensi;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\KiosPresensi;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KiosPresensiPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $perangkat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        $this->perangkat = User::factory()->create(['username' => 'gerbang1', 'password' => 'rahasia-baru-123']);
        $this->perangkat->assignRole(Peran::PerangkatPresensi->value);
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bolehMembuka(): array
    {
        return [
            'perangkat' => ['perangkat'],
            'petugas' => ['petugas'],
            'operator' => ['operator'],
        ];
    }

    #[DataProvider('bolehMembuka')]
    public function test_the_device_the_petugas_and_the_operator_open_the_kiosk(string $siapa): void
    {
        $user = match ($siapa) {
            'perangkat' => $this->perangkat,
            'operator' => User::factory()->operator()->create(),
            default => tap(Ptk::factory()->create()->user, fn (User $guru) => $guru->assignRole(Peran::PetugasPresensi->value)),
        };

        $this->actingAs($user)
            ->get(KiosPresensi::getUrl())
            ->assertOk()
            ->assertSee('Tempelkan kartu')
            ->assertSee('interceptRequest', false);
    }

    public function test_a_teacher_without_an_attendance_role_cannot_open_the_kiosk(): void
    {
        $this->actingAs(Ptk::factory()->create()->user)
            ->get(KiosPresensi::getUrl())
            ->assertForbidden();
    }

    public function test_a_panel_user_without_the_scan_permission_cannot_open_the_kiosk(): void
    {
        Role::findByName(Peran::Operator->value, 'web')->revokePermissionTo('Pindai:PresensiHarian');

        $this->actingAs(User::factory()->operator()->create())
            ->get(KiosPresensi::getUrl())
            ->assertForbidden();
    }

    public function test_the_device_account_is_always_remembered_and_others_only_when_asked(): void
    {
        $operator = User::factory()->operator()->create(['username' => 'siti', 'password' => 'rahasia-baru-123', 'remember_token' => null]);
        $this->perangkat->forceFill(['remember_token' => null])->save();

        Livewire::test(Login::class)
            ->fillForm(['username' => 'siti', 'password' => 'rahasia-baru-123', 'remember' => false])
            ->call('authenticate');
        $this->assertNull($operator->refresh()->remember_token);
        Filament::auth()->logout();

        Livewire::test(Login::class)
            ->fillForm(['username' => 'gerbang1', 'password' => 'rahasia-baru-123', 'remember' => false])
            ->call('authenticate')
            ->assertRedirect(KiosPresensi::getUrl());
        $this->assertNotNull($this->perangkat->refresh()->remember_token);
    }

    /**
     * The look-up of the device account runs the same queries whether the
     * username exists or not, so a wrong sign-in does not tell them apart.
     */
    public function test_the_device_look_up_is_the_same_for_a_known_and_an_unknown_username(): void
    {
        $hitung = function (string $username): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(Login::class)
                ->fillForm(['username' => $username, 'password' => 'salah-sekali-123'])
                ->call('authenticate')
                ->assertHasFormErrors(['username']);
            $jumlah = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $jumlah;
        };

        $this->assertSame($hitung('tidak-ada'), $hitung('gerbang1'));
    }

    public function test_a_device_lands_on_the_kiosk_after_signing_in_and_others_on_the_dashboard(): void
    {
        Livewire::test(Login::class)
            ->fillForm(['username' => 'gerbang1', 'password' => 'rahasia-baru-123'])
            ->call('authenticate')
            ->assertRedirect(KiosPresensi::getUrl());

        Filament::auth()->logout();
        User::factory()->operator()->create(['username' => 'siti', 'password' => 'rahasia-baru-123']);

        Livewire::test(Login::class)
            ->fillForm(['username' => 'siti', 'password' => 'rahasia-baru-123'])
            ->call('authenticate')
            ->assertRedirect(Filament::getPanel('admin')->getUrl());
    }

    public function test_a_scan_shows_the_name_the_time_and_the_status_with_a_signed_photo(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 07:27:30', 'Asia/Makassar'));
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Santoso', 'foto' => 'foto-pengguna/budi.png']))->create();
        PenempatanRombel::factory()->for($siswa)->for(Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']))->create();
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $siswa->id]);
        $this->actingAs($this->perangkat);

        $kios = Livewire::test(KiosPresensi::class)
            ->call('pindai', "0012345678\r\n")
            ->assertSet('hasil.diterima', true)
            ->assertSet('hasil.nama', 'Budi Santoso')
            ->assertSet('hasil.keterangan', 'X-A')
            ->assertSet('hasil.status', 'Terlambat 12 menit')
            ->assertSet('hasil.jam', '07.27')
            ->assertSee('Terlambat 12 menit');

        $foto = (string) $kios->get('hasil.foto');
        $this->assertStringContainsString('/presensi/foto/'.$siswa->user_id, $foto);
        $this->assertStringContainsString('signature=', $foto);
    }

    public function test_the_scan_answers_with_the_kind_of_result_for_the_sound(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 07:10:00', 'Asia/Makassar'));
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $siswa = Siswa::factory()->create();
        PenempatanRombel::factory()->for($siswa)->for(Rombel::factory()->for($tahunAjaran)->create())->create();
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $siswa->id]);
        $this->actingAs($this->perangkat);

        Livewire::test(KiosPresensi::class)
            ->call('pindai', '0012345678')
            ->assertReturned('diterima')
            ->assertSeeHtml('class="kios-hasil diterima"')
            ->call('pindai', '0012345678')
            ->assertReturned('ganda')
            ->assertSeeHtml('class="kios-hasil ganda"')
            ->call('pindai', '00BC614E')
            ->assertReturned('ditolak')
            ->assertSeeHtml('class="kios-hasil ditolak"')
            ->call('pindai', '99999')
            ->assertReturned('ditolak')
            ->assertSeeHtml('class="kios-hasil ditolak"')
            ->call('pindai', '  ')
            ->assertReturned(null);
    }

    public function test_a_refused_scan_shows_the_reason(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 07:00:00', 'Asia/Makassar'));
        $this->actingAs($this->perangkat);

        Livewire::test(KiosPresensi::class)
            ->call('pindai', '99999')
            ->assertSet('hasil.diterima', false)
            ->assertSet('hasil.pesan', 'Kartu tidak dikenal.')
            ->assertSet('hasil.foto', null);
    }

    public function test_an_empty_reading_is_ignored(): void
    {
        $this->actingAs($this->perangkat);

        Livewire::test(KiosPresensi::class)
            ->call('pindai', '   ')
            ->assertSet('hasil', null);

        $this->assertSame(0, ScanPresensi::query()->count());
    }

    public function test_the_keep_alive_call_answers_with_the_school_clock(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 09:41:00', 'Asia/Makassar'));
        $this->actingAs($this->perangkat);

        Livewire::test(KiosPresensi::class)
            ->call('tetapHidup')
            ->assertSet('jamServer', '09.41');
    }

    /**
     * 2026-12-01 09:41:30 WITA is 01:41:30 UTC, epoch 1796089290 s. The page
     * gets the server time in milliseconds and the school's time zone, so the
     * browser clock follows the server whatever the device clock says.
     */
    public function test_the_page_and_the_keep_alive_give_the_server_time_and_the_school_time_zone(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 09:41:30', 'Asia/Makassar'));
        $this->actingAs($this->perangkat);

        $kios = Livewire::test(KiosPresensi::class)
            ->assertSet('waktuServerMs', 1796089290000)
            ->assertSet('zonaWaktu', 'Asia/Makassar');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 09:46:30', 'Asia/Makassar'));
        $kios->call('tetapHidup')
            ->assertReturned(['ms' => 1796089590000, 'zona' => 'Asia/Makassar'])
            ->assertSet('waktuServerMs', 1796089590000);
    }

    /**
     * Every public method of a Livewire page can be called from the browser.
     * The kiosk has only pindai (a card or QR reading) and tetapHidup besides
     * canAccess and mount: no manual entry.
     */
    public function test_the_kiosk_points_a_forgotten_card_to_presensi_harian_and_takes_no_manual_entry(): void
    {
        $this->actingAs($this->perangkat)
            ->get(KiosPresensi::getUrl())
            ->assertOk()
            ->assertSeeText('Kartu ketinggalan? Catat lewat Presensi Harian dengan akun Anda.');

        $metodePublik = collect((new ReflectionClass(KiosPresensi::class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->filter(fn (ReflectionMethod $metode): bool => $metode->getDeclaringClass()->getName() === KiosPresensi::class)
            ->map(fn (ReflectionMethod $metode): string => $metode->getName())
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['canAccess', 'mount', 'pindai', 'tetapHidup'], $metodePublik);
    }

    /**
     * The hidden field takes what the readers type; on a phone, inputmode
     * "none" keeps the on-screen keyboard from covering the kiosk when the
     * field takes the focus (checked by hand, K13).
     */
    public function test_the_hidden_card_field_asks_for_no_on_screen_keyboard(): void
    {
        $halaman = $this->actingAs($this->perangkat)
            ->get(KiosPresensi::getUrl())
            ->assertOk();

        $this->assertSame(1, preg_match('/<input\b[^>]*x-ref="kode".*?\/>/s', (string) $halaman->getContent(), $kolom));
        $this->assertStringContainsString('inputmode="none"', $kolom[0]);
    }

    /**
     * The QR reader for the camera is served by this server, never a CDN:
     * the barcode-detector 3.2.5 ponyfill (IIFE) and the zxing-wasm 3.1.8
     * reader it was built for, with the sha256 written in
     * public/vendor/kios-qr/README.md, and every script of the page comes
     * from this server.
     */
    public function test_the_qr_reader_comes_from_this_server_with_its_checked_files(): void
    {
        $berkas = [
            'barcode-detector-3.2.5.ponyfill.iife.js' => '0df035ef68b362e79ff2dba2f70834df075eb91e38b0f4f5c962df7a57aeaa6c',
            'zxing-wasm-3.1.8.reader.wasm' => '8451d7fe72f3d8e9ced56c7b6805e8bab88a0c218bfcd25c47c0a999e8188f3d',
            'LICENSE' => 'fb506e4ade12d7a9efa67c9d76a9a28c8e15d347ca49a69e48e29b40b34ad2ab',
            'LICENSE-zxing-cpp' => 'c6596eb7be8581c18be736c846fb9173b69eccf6ef94c5135893ec56bd92ba08',
            'LICENSE-zxing-wasm-cpp' => '80caa1dd3fca8e626335ca3b936c97b71463241718f77d51589727a8cfd9b41b',
            'LICENSE-libzueci' => '8ba01d36c5f5786811eb7f92f19756e620a55b7a149216eab6edfa733a15c766',
        ];

        foreach ($berkas as $nama => $sha256) {
            $this->assertFileExists(public_path("vendor/kios-qr/{$nama}"));
            $this->assertSame($sha256, hash_file('sha256', public_path("vendor/kios-qr/{$nama}")), $nama);
        }

        $halaman = $this->actingAs($this->perangkat)
            ->get(KiosPresensi::getUrl())
            ->assertOk()
            ->assertSee(asset('vendor/kios-qr/barcode-detector-3.2.5.ponyfill.iife.js'), false)
            ->assertSee(asset('vendor/kios-qr/zxing-wasm-3.1.8.reader.wasm'), false);

        preg_match_all('/<script\b[^>]*\bsrc="([^"]+)"/i', (string) $halaman->getContent(), $skrip);
        $this->assertNotEmpty($skrip[1]);

        foreach ($skrip[1] as $sumber) {
            $this->assertStringStartsWith(url('/').'/', html_entity_decode($sumber), $sumber);
        }
    }

    /**
     * The web server sends the reader's .wasm as application/wasm, so the
     * browser can compile it while it downloads (K1 in
     * docs/uji-manual-kios.md). The rule sits outside the rewrite block and
     * leaves the front controller rule in place.
     */
    public function test_the_web_server_serves_wasm_files_as_application_wasm(): void
    {
        $htaccess = (string) file_get_contents(public_path('.htaccess'));

        $this->assertMatchesRegularExpression(
            '/^<IfModule mod_mime\.c>\R\s*AddType application\/wasm \.wasm\R<\/IfModule>$/m',
            $htaccess,
        );
        $this->assertStringContainsString('RewriteRule ^ index.php [L]', $htaccess);
    }

    public function test_the_page_keeps_polling_while_hidden(): void
    {
        $this->actingAs($this->perangkat);

        Livewire::test(KiosPresensi::class)->assertSeeHtml('wire:poll.300s.keep-alive="tetapHidup"');
    }
}
