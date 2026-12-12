<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Pages\PeriksaKartu;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PeriksaKartuPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        $this->operator = User::factory()->operator()->create();
        $tahunAjaran = TahunAjaran::factory()->create(['status_aktif' => true]);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'A']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bolehMembuka(): array
    {
        return [
            'operator' => ['operator'],
            'super admin' => ['super_admin'],
            'petugas presensi' => ['petugas'],
        ];
    }

    #[DataProvider('bolehMembuka')]
    public function test_operator_super_admin_dan_petugas_presensi_membuka_layar_dan_menunya_tampil(string $siapa): void
    {
        $user = match ($siapa) {
            'operator' => $this->operator,
            'super_admin' => User::factory()->superAdmin()->create(),
            default => tap(Ptk::factory()->create()->user, fn (User $guru) => $guru->assignRole(Peran::PetugasPresensi->value)),
        };

        $this->actingAs($user)->get(PeriksaKartu::getUrl())->assertOk()->assertSee('Periksa Kartu');
        $this->assertContains('Periksa Kartu', $this->labelMenu());
    }

    public function test_guru_biasa_dan_perangkat_presensi_ditolak_dan_menu_tidak_tampil(): void
    {
        $guru = Ptk::factory()->create()->user;
        $this->actingAs($guru)->get(PeriksaKartu::getUrl())->assertForbidden();
        $this->assertNotContains('Periksa Kartu', $this->labelMenu());

        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        $this->actingAs($perangkat)->get(PeriksaKartu::getUrl())->assertForbidden();
        $this->assertNotContains('Periksa Kartu', $this->labelMenu());
    }

    public function test_wali_dan_siswa_ditolak(): void
    {
        $siswa = $this->siswa('Budi')->user;
        $this->actingAs($siswa)->get(PeriksaKartu::getUrl())->assertForbidden();

        $wali = User::factory()->create();
        $wali->assignRole(Peran::Wali->value);
        $this->actingAs($wali)->get(PeriksaKartu::getUrl())->assertForbidden();
    }

    public function test_kartu_rfid_aktif_siswa_menampilkan_nama_foto_rombel_status_dan_jenis(): void
    {
        $this->freezeTime();
        $budi = $this->siswa('Budi Santoso', foto: 'foto-pengguna/budi.jpg');
        $this->kartu($budi, '0012345678');
        $urlFoto = URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $budi->user_id]);

        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', '0012345678')
            ->call('periksa')
            ->assertSee('Kartu aktif')
            ->assertSee('Budi Santoso')
            ->assertSee('rombel X-A')
            ->assertSee('Status: Aktif')
            ->assertSee('Jenis: RFID')
            ->assertSee('0012345678')
            ->assertSeeHtml('src="'.e($urlFoto).'"')
            ->assertDontSee('TIDAK aktif');
    }

    public function test_siswa_tanpa_foto_tampil_inisial_tanpa_tautan_foto(): void
    {
        $budi = $this->siswa('Budi Santoso');
        $this->kartu($budi, '0012345678');

        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', '0012345678')
            ->call('periksa')
            ->assertSee('Budi Santoso')
            ->assertSeeHtml('<div class="inisial" aria-hidden="true">B</div>')
            ->assertDontSeeHtml('presensi/foto');
    }

    public function test_kartu_qr_aktif_menampilkan_jenis_qr_dan_kode_tersamar(): void
    {
        $budi = $this->siswa('Budi Santoso');
        $qr = $this->service()->tambah($this->operator, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'qr']);

        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', strtolower($qr->kode))
            ->call('periksa')
            ->assertSee('Kartu aktif')
            ->assertSee('Jenis: QR')
            ->assertSee('****'.substr($qr->kode, -4))
            ->assertDontSee($qr->kode)
            ->assertSet('bacaan', '');
    }

    public function test_kartu_guru_menampilkan_nama_lengkap_bergelar_dan_keterangan_guru(): void
    {
        $ptk = Ptk::factory()->create(['user_id' => User::factory()->create(['name' => 'Hafida'])->id, 'gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.']);
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => null, 'ptk_id' => $ptk->id]);

        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', '0012345678')
            ->call('periksa')
            ->assertSee('Kartu aktif')
            ->assertSee('Dra. Hafida, S.Pd.')
            ->assertSee('Guru')
            ->assertSee('Status: Aktif');
    }

    public function test_kartu_staf_menampilkan_keterangan_tendik(): void
    {
        $ptk = Ptk::factory()->tendik()->create(['user_id' => User::factory()->create(['name' => 'Rina'])->id]);
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => null, 'ptk_id' => $ptk->id]);

        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', '0012345678')
            ->call('periksa')
            ->assertSee('Rina')
            ->assertSee('Tendik');
    }

    public function test_kartu_nonaktif_tertulis_tidak_aktif_dengan_pemilik_terakhir_alasan_dan_tanggal(): void
    {
        $citra = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        KartuPresensi::factory()->create([
            'kode' => '0012345678',
            'siswa_id' => $citra->id,
            'alasan_nonaktif' => AlasanNonaktifKartu::Lulus,
            'dinonaktifkan_pada' => '2026-12-10 08:30:00',
        ]);

        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', '0012345678')
            ->call('periksa')
            ->assertSee('Kartu TIDAK aktif')
            ->assertSee('Citra Lestari')
            ->assertSee('Status: Lulus')
            ->assertSee('Alasan nonaktif: Lulus')
            ->assertSee('Dinonaktifkan: 10/12/2026 08:30')
            ->assertDontSee('Kartu aktif');
    }

    public function test_uid_sah_yang_tidak_ada_kartunya_dinyatakan_belum_terdaftar(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', '0099999999')
            ->call('periksa')
            ->assertSee('Kartu belum terdaftar')
            ->assertSee('0099999999')
            ->assertDontSee('Kartu aktif');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function bacaanTakSah(): array
    {
        return [
            'heksadesimal' => ['00BC614E', 'UID hanya boleh berisi angka 0–9. Bacaan heksadesimal (berisi huruf A–F) ditolak; atur pembaca agar mengetik 10 angka desimal.'],
            'terlalu pendek' => ['12345678', 'UID harus tepat 10 angka, bacaan ini 8 angka.'],
        ];
    }

    #[DataProvider('bacaanTakSah')]
    public function test_bacaan_tak_sah_memakai_alasan_dari_periksa_uid(string $bacaan, string $alasan): void
    {
        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', $bacaan)
            ->call('periksa')
            ->assertSee($alasan)
            ->assertSee('Bacaan tidak sah')
            ->assertDontSee('Kartu aktif')
            ->assertDontSee('Kartu belum terdaftar');
    }

    public function test_bacaan_dengan_spasi_di_tengah_memakai_alasan_dari_periksa_uid(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', '1234 56789')
            ->call('periksa')
            ->assertSee('Bacaan tidak sah')
            ->assertSee('UID tidak boleh berisi spasi di tengah angka.');
    }

    public function test_hasil_lama_hilang_di_setiap_bacaan_baru_dan_sebaliknya(): void
    {
        $budi = $this->siswa('Budi Santoso');
        $this->kartu($budi, '0012345678');

        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', '0012345678')
            ->call('periksa')
            ->assertSee('Budi Santoso')
            ->set('bacaan', '12345678')
            ->call('periksa')
            ->assertSee('UID harus tepat 10 angka')
            ->assertDontSee('Budi Santoso')
            ->assertDontSee('Kartu aktif')
            ->set('bacaan', '0012345678')
            ->call('periksa')
            ->assertSee('Budi Santoso')
            ->assertDontSee('UID harus tepat 10 angka')
            ->set('bacaan', '0099999999')
            ->call('periksa')
            ->assertSee('Kartu belum terdaftar')
            ->assertDontSee('Budi Santoso');
    }

    public function test_bacaan_kosong_tidak_melakukan_apa_apa_dan_hasil_lama_tetap(): void
    {
        $budi = $this->siswa('Budi Santoso');
        $this->kartu($budi, '0012345678');

        $this->actingAs($this->operator);

        Livewire::test(PeriksaKartu::class)
            ->call('periksa')
            ->assertSet('hasil', null)
            ->assertNotDispatched('fokus-bacaan')
            ->set('bacaan', '0012345678')
            ->call('periksa')
            ->set('bacaan', '   ')
            ->call('periksa')
            ->assertSee('Budi Santoso')
            ->assertNotDispatched('fokus-bacaan');
    }

    public function test_kolom_bacaan_dikosongkan_dan_fokus_diminta_sesudah_setiap_bacaan(): void
    {
        $budi = $this->siswa('Budi Santoso');
        $this->kartu($budi, '0012345678');

        $this->actingAs($this->operator);

        foreach (['0012345678', '0099999999', '12345'] as $bacaan) {
            Livewire::test(PeriksaKartu::class)
                ->set('bacaan', $bacaan)
                ->call('periksa')
                ->assertSet('bacaan', '')
                ->assertDispatched('fokus-bacaan');
        }
    }

    public function test_kolom_bacaan_autofocus_dan_pendengar_fokus_terpasang_di_markup(): void
    {
        $this->actingAs($this->operator);

        $this->get(PeriksaKartu::getUrl())
            ->assertOk()
            ->assertSee('id="kolom-bacaan"', false)
            ->assertSee('autofocus', false)
            ->assertSee('x-on:fokus-bacaan.window', false)
            ->assertSee('wire:keydown.enter="periksa"', false);
    }

    public function test_layar_tidak_menulis_kartu_maupun_log_aktivitas(): void
    {
        $budi = $this->siswa('Budi Santoso');
        $this->kartu($budi, '0012345678');
        KartuPresensi::factory()->nonaktif()->create(['kode' => '0087654321', 'siswa_id' => $budi->id]);

        $this->actingAs($this->operator);
        $kartuSebelum = KartuPresensi::query()->count();
        $logSebelum = Activity::query()->count();

        Livewire::test(PeriksaKartu::class)
            ->set('bacaan', '0012345678')->call('periksa')
            ->set('bacaan', '0087654321')->call('periksa')
            ->set('bacaan', '0099999999')->call('periksa')
            ->set('bacaan', '123')->call('periksa');

        $this->assertSame($kartuSebelum, KartuPresensi::query()->count());
        $this->assertSame($logSebelum, Activity::query()->count());
    }

    /**
     * Label semua item menu yang tampil bagi pengguna yang sedang masuk.
     *
     * @return list<string>
     */
    private function labelMenu(): array
    {
        $label = [];

        foreach (Filament::getNavigation() as $grup) {
            foreach ($grup->getItems() as $item) {
                $label[] = (string) $item->getLabel();
            }
        }

        return $label;
    }

    private function siswa(string $nama, StatusSiswa $status = StatusSiswa::Aktif, ?string $foto = null): Siswa
    {
        $siswa = Siswa::factory()->create(['user_id' => User::factory()->create(['name' => $nama, 'foto' => $foto])->id, 'status' => $status]);
        PenempatanRombel::factory()->create(['siswa_id' => $siswa->id, 'rombel_id' => $this->rombel->id]);

        return $siswa;
    }

    private function kartu(Siswa $siswa, string $uid): KartuPresensi
    {
        return KartuPresensi::factory()->create(['kode' => $uid, 'siswa_id' => $siswa->id]);
    }

    private function service(): KartuPresensiService
    {
        return app(KartuPresensiService::class);
    }
}
